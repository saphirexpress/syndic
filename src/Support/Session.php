<?php
declare(strict_types=1);

namespace App\Support;

/** Enveloppe de la session PHP : cookie sécurisé, expiration, flash, jeton CSRF. */
final class Session
{
    private ?array $currentUser = null;
    private bool $secure = false;

    public function __construct(private int $idleSeconds, private int $absoluteSeconds) {}

    public function start(?bool $secure = null): void
    {
        $this->secure = $secure ?? $this->secure;
        $secure = $this->secure;
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('syndic_session');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        $_SESSION['created_at']    ??= time();
        $_SESSION['last_activity'] ??= time();
    }

    /** Détruit la session si elle a expiré (inactivité ou durée absolue). @return bool true si expirée */
    public function enforceTimeout(bool $secure): bool
    {
        $now     = time();
        $expired = ($now - (int)$_SESSION['last_activity']) > $this->idleSeconds
                || ($now - (int)$_SESSION['created_at']) > $this->absoluteSeconds;

        if ($expired) {
            $this->destroy();
            $this->start($secure);
            return true;
        }
        $_SESSION['last_activity'] = $now;
        return false;
    }

    public function destroy(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => 1, 'path' => $p['path'], 'secure' => $p['secure'],
                'httponly' => true, 'samesite' => 'Lax']);
            session_destroy();
        }
        $this->currentUser = null;
    }

    /** Après connexion : nouvel identifiant (anti-fixation) et nouveau jeton CSRF. */
    public function login(int $userId): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id']       = $userId;
        $_SESSION['created_at']    = time();
        $_SESSION['last_activity'] = time();
        $_SESSION['csrf']          = bin2hex(random_bytes(32));
    }

    public function regenerate(): void
    {
        session_regenerate_id(true);
    }

    public function userId(): ?int
    {
        return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    }

    public function setCurrentUser(?array $user): void { $this->currentUser = $user; }
    public function currentUser(): ?array { return $this->currentUser; }

    public function csrfToken(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    /** Jeton à usage unique : empêche le double envoi d'un formulaire financier. */
    public function issueFormToken(): string
    {
        $t = bin2hex(random_bytes(16));
        $tokens = $_SESSION['form_tokens'] ?? [];
        $tokens[$t] = time();
        $_SESSION['form_tokens'] = array_slice($tokens, -20, null, true);
        return $t;
    }

    /** Consomme le jeton : true la première fois seulement (la session est verrouillée par PHP pendant la requête). */
    public function consumeFormToken(string $t): bool
    {
        if ($t === '' || !isset($_SESSION['form_tokens'][$t])) {
            return false;
        }
        unset($_SESSION['form_tokens'][$t]);
        return true;
    }

    public function flash(string $type, string $message): void
    {
        $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
    }

    /** @return list<array{type:string,message:string}> */
    public function pullFlash(): array
    {
        $f = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return $f;
    }
}
