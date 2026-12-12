<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Adresse IP du client. Par défaut : REMOTE_ADDR uniquement (X-Forwarded-For est falsifiable).
 * Derrière un reverse proxy connu (TRUSTED_PROXIES), on lit X-Forwarded-For de droite à gauche en ignorant
 * les proxys de confiance : la première adresse restante est celle du client, un en-tête forgé ne passe donc pas.
 * Sans cela, tous les visiteurs auraient l'IP du proxy et le blocage anti force brute (par IP) pénaliserait tout le monde.
 */
final class ClientIp
{
    /** @param list<string> $trusted adresses IP ou plages CIDR (ex. « 10.0.0.0/8 ») */
    public static function resolve(string $remoteAddr, string $forwardedFor, array $trusted): string
    {
        $remote = filter_var($remoteAddr, FILTER_VALIDATE_IP) ? $remoteAddr : '0.0.0.0';
        if ($trusted === [] || !self::isTrusted($remote, $trusted) || trim($forwardedFor) === '') {
            return $remote;
        }
        $hops = array_reverse(array_map('trim', explode(',', $forwardedFor)));
        foreach ($hops as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                return $remote;              // en-tête illisible : on ne devine pas
            }
            if (!self::isTrusted($ip, $trusted)) {
                return $ip;
            }
        }
        return $remote;
    }

    /** @param list<string> $list */
    public static function isTrusted(string $ip, array $list): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) return false;
        foreach ($list as $entry) {
            $entry = trim($entry);
            if ($entry === '') continue;
            [$net, $bits] = array_pad(explode('/', $entry, 2), 2, null);
            $nb = @inet_pton($net);
            if ($nb === false || strlen($nb) !== strlen($bin)) continue;   // IPv4 vs IPv6
            $max = strlen($nb) * 8;
            $bits = $bits === null ? $max : (int)$bits;
            if ($bits < 0 || $bits > $max) continue;
            $full = intdiv($bits, 8); $rest = $bits % 8;
            if (substr($bin, 0, $full) !== substr($nb, 0, $full)) continue;
            if ($rest === 0) return true;
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($bin[$full]) & $mask) === (ord($nb[$full]) & $mask)) return true;
        }
        return false;
    }
}
