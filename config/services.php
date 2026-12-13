<?php
declare(strict_types=1);

use App\Controllers\{ApartmentController, AuthController, CashController, ContributionController, DashboardController, ExpenseController, PaymentController, ProfileController, RecurringExpenseController, ReportController, UserController};
use App\Database\Connection;
use App\Middleware\{AuthMiddleware, CsrfMiddleware, RoleMiddleware, SecurityHeadersMiddleware, SessionMiddleware};
use App\Repositories\{ApartmentRepository, AuditLogRepository, CashRepository, DashboardRepository, ReconciliationRepository, ContributionRepository, ExpenseCategoryRepository, ExpenseRepository, LoginAttemptRepository, PaymentRepository, RecurringExpenseRepository, ReportRepository, SettingRepository, TransactionRepository, UserRepository};
use App\Services\{ApartmentService, AuthService, CashService, DashboardService, ReconciliationService, ContributionService, ExpenseService, PaymentService, ReceiptService, RecurringExpenseService, ReportPdf, ReportService, UserService};
use App\Support\{ReceiptStorage, Session, TwigExtension};
use Slim\Views\Twig;

/** Câblage manuel des dépendances (pas de conteneur DI : l'application est petite). */
return static function (array $config): array {
    $pdo     = Connection::make($config['db']);
    $session = new Session($config['session']['idle_minutes'] * 60, $config['session']['absolute_minutes'] * 60);

    $twig = Twig::create($config['paths']['templates'], [
        'cache' => $config['debug'] ? false : $config['paths']['cache'],
    ]);
    $twig->addExtension(new TwigExtension($session));

    $users      = new UserRepository($pdo);
    $apartments = new ApartmentRepository($pdo);
    $audit      = new AuditLogRepository($pdo);
    $attempts   = new LoginAttemptRepository($pdo);

    $auth        = new AuthService($users, $attempts, $audit, $session);
    $userService = new UserService($users, $apartments, $audit);
    $apartmentService = new ApartmentService($apartments, $audit);

    $settings      = new SettingRepository($pdo);
    $contributions = new ContributionRepository($pdo);
    $payments      = new PaymentRepository($pdo);
    $transactions  = new TransactionRepository($pdo);
    $contribService = new ContributionService($contributions, $settings, $audit);
    $paymentService = new PaymentService($pdo, $payments, $contributions, $transactions, $apartments, $audit);
    $cashRepo       = new CashRepository($pdo);    $cashService    = new CashService($pdo, $cashRepo, $transactions, $audit);
    $reconciliation = new ReconciliationService(new ReconciliationRepository($pdo));
    $dashboard      = new DashboardService(new DashboardRepository($pdo), $cashService, $apartments, $apartmentService);
    $storage        = new ReceiptStorage($pdo);
    $categories     = new ExpenseCategoryRepository($pdo);
    $expenseRepo    = new ExpenseRepository($pdo);
    $recurringRepo  = new RecurringExpenseRepository($pdo);
    $expenseService = new ExpenseService($pdo, $expenseRepo, $categories, $transactions, $audit, $storage);
    $recurringService = new RecurringExpenseService($recurringRepo, $expenseRepo, $categories, $audit);
    $reportService  = new ReportService(new ReportRepository($pdo), new DashboardRepository($pdo), $cashRepo, $cashService, $apartments, $settings);
    $reportPdf      = new ReportPdf($twig, $config['paths']['cache']);
    $receipts       = new ReceiptService($twig, $payments, $settings, $config['paths']['cache']);

    return [
        'twig'    => $twig,
        'session' => $session,
        'mw' => [
            'security' => new SecurityHeadersMiddleware($config['force_https']),
            'session' => new SessionMiddleware($session),
            'csrf'    => new CsrfMiddleware($session),
            'auth'    => new AuthMiddleware($session, $users),
            'admin'   => new RoleMiddleware('admin'),
        ],
        'ctl' => [
            'dashboard' => new DashboardController($twig, $dashboard),
            'backup'    => new \App\Controllers\BackupController($pdo, $config['db']['database'], $audit),
            'report'    => new ReportController($twig, $reportService, $reportPdf, $apartments, $audit),
            'auth'      => new AuthController($twig, $auth, $session, $config['trusted_proxies']),
            'users'     => new UserController($twig, $users, $apartments, $userService, $session),
            'profile'   => new ProfileController($twig, $users, $auth, $audit, $session),
            'cash'      => new CashController($twig, $cashRepo, $cashService, $reconciliation, $audit, $session),
            'expense'   => new ExpenseController($twig, $expenseRepo, $categories, $expenseService, $storage, $session),
            'recurring' => new RecurringExpenseController($twig, $recurringRepo, $categories, $recurringService, $session),
            'contribution' =>new ContributionController($twig, $contributions, $contribService, $session),
            'payment'   => new PaymentController($twig, $payments, $contributions, $apartments, $paymentService, $receipts, $session),
            'apartment' =>new ApartmentController($twig, $apartments, $apartmentService, $session),
        ],
    ];
};
