<?php
declare(strict_types=1);

/**
 * Route table for the mobile API. Loaded by index.php with $router and $req in scope.
 * Paths are relative to /api  (e.g. '/v1/health' => /api/v1/health).
 */

use Api\Auth;
use Api\Controllers\{AuthController, ClientController, IbController, AdminController, MetaController, PushController, EventsController, UploadController, TradingController, TradeController, MarketController, NewsController, SignalsController,
    RewardsController, ContestsController, AcademyController, PaymentsController, SecurityController};

/** @var \Api\Core\Router $router */

$client = [Auth::require('client')];
$ib     = [Auth::require('ib')];
$admin  = [Auth::require('admin')];
$any    = [Auth::require('client', 'ib', 'admin')];

// ── Public ────────────────────────────────────────────────────────────────────
$router->get ('/v1/health',        [MetaController::class, 'health']);
$router->get ('/v1/meta/branding', [MetaController::class, 'branding']);
$router->get ('/v1/meta/help',     [MetaController::class, 'help']);
$router->post('/v1/events',        [EventsController::class, 'track']); // analytics (soft auth)
$router->post('/v1/payments/webhook/{provider}', [PaymentsController::class, 'webhook']); // PSP callback (secret-verified)

// ── Auth ──────────────────────────────────────────────────────────────────────
$router->post('/v1/auth/login',           [AuthController::class, 'login']);
$router->post('/v1/auth/register',            [AuthController::class, 'register']);
$router->post('/v1/auth/verify-email',        [AuthController::class, 'verifyEmail']);
$router->post('/v1/auth/resend-verification', [AuthController::class, 'resendVerification']);
$router->post('/v1/auth/2fa',             [AuthController::class, 'twofa']);
$router->post('/v1/auth/refresh',         [AuthController::class, 'refresh']);
$router->post('/v1/auth/forgot-password', [AuthController::class, 'forgotPassword']);
$router->post('/v1/auth/reset-password',  [AuthController::class, 'resetPassword']);
$router->get ('/v1/auth/me',              [AuthController::class, 'me'],             $any);
$router->post('/v1/auth/logout',          [AuthController::class, 'logout'],         $any);
$router->post('/v1/auth/change-password', [AuthController::class, 'changePassword'], $any);

// ── Push notifications (any authenticated role) ───────────────────────────────
$router->post('/v1/push/register',   [PushController::class, 'register'],   $any);
$router->post('/v1/push/unregister', [PushController::class, 'unregister'], $any);

// ── Client ──────────────────────────────────────────────────────────────────────
$router->get ('/v1/client/dashboard',                 [ClientController::class, 'dashboard'],        $client);
$router->get ('/v1/client/accounts',                  [ClientController::class, 'accounts'],         $client);
$router->get ('/v1/client/account-groups',            [ClientController::class, 'accountGroups'],    $client);
$router->post('/v1/client/accounts',                  [ClientController::class, 'createAccount'],    $client);
// Funding extras: online/crypto deposits, saved methods, currency exchange
$router->get ('/v1/client/payment-methods',           [PaymentsController::class, 'methods'],        $client);
$router->post('/v1/client/deposits/online',           [PaymentsController::class, 'onlineDeposit'],  $client);
$router->post('/v1/client/deposits/crypto',           [PaymentsController::class, 'cryptoDeposit'],  $client);
$router->get ('/v1/client/saved-methods',             [PaymentsController::class, 'savedMethods'],   $client);
$router->post('/v1/client/saved-methods',             [PaymentsController::class, 'addSavedMethod'], $client);
$router->delete('/v1/client/saved-methods/{id}',      [PaymentsController::class, 'deleteSavedMethod'], $client);
$router->get ('/v1/client/exchange/quote',            [PaymentsController::class, 'exchangeQuote'],  $client);
$router->post('/v1/client/exchange',                  [PaymentsController::class, 'exchange'],       $client);
$router->get ('/v1/client/accounts/{login}/deals',    [ClientController::class, 'deals'],            $client);
$router->get ('/v1/client/transactions',              [ClientController::class, 'transactions'],     $client);
$router->get ('/v1/client/deposits',                  [ClientController::class, 'deposits'],         $client);
$router->post('/v1/client/deposits',                  [ClientController::class, 'createDeposit'],    $client);
$router->get ('/v1/client/withdrawals',               [ClientController::class, 'withdrawals'],      $client);
$router->post('/v1/client/withdrawals',               [ClientController::class, 'createWithdrawal'], $client);
$router->post('/v1/client/transfers',                 [ClientController::class, 'transfer'],         $client);
$router->get ('/v1/client/notifications',             [ClientController::class, 'notifications'],    $client);
$router->post('/v1/client/notifications/{id}/read',   [ClientController::class, 'markNotification'], $client);
$router->get ('/v1/client/tickets',                   [ClientController::class, 'tickets'],          $client);
$router->get ('/v1/client/tickets/{id}',              [ClientController::class, 'ticket'],           $client);
$router->post('/v1/client/tickets',                   [ClientController::class, 'createTicket'],     $client);
$router->post('/v1/client/tickets/{id}/reply',        [ClientController::class, 'replyTicket'],      $client);
$router->get ('/v1/client/profile',                   [ClientController::class, 'profile'],          $client);
$router->put ('/v1/client/profile',                   [ClientController::class, 'updateProfile'],    $client);
$router->get ('/v1/client/promotions',                [ClientController::class, 'promotions'],       $client);
$router->get ('/v1/client/accounts/{login}/statement',[TradingController::class, 'statement'],       $client);
// IB folded into client, plus Copy Trading / PAMM / transfer history modules
$router->get ('/v1/client/ib',                        [ClientController::class, 'ib'],               $client);
$router->get ('/v1/client/ib/network',                [ClientController::class, 'ibNetwork'],        $client);
$router->get ('/v1/client/ib/commissions',            [ClientController::class, 'ibCommissions'],    $client);
$router->get ('/v1/client/copytrading',               [ClientController::class, 'copyTrading'],      $client);
$router->post('/v1/client/copytrading/subscribe',     [ClientController::class, 'copySubscribe'],    $client);
$router->post('/v1/client/copytrading/{id}/cancel',   [ClientController::class, 'copyCancel'],       $client);
$router->get ('/v1/client/copytrading/provider',      [ClientController::class, 'providerStatus'],   $client);
$router->post('/v1/client/copytrading/become-provider',[ClientController::class, 'becomeProvider'],  $client);
$router->get ('/v1/client/copytrading/followers',     [ClientController::class, 'copyFollowers'],    $client);
// Engagement: loyalty/rewards, contests, academy
$router->get ('/v1/client/loyalty',                   [RewardsController::class, 'loyalty'],         $client);
$router->get ('/v1/client/rewards',                   [RewardsController::class, 'rewards'],         $client);
$router->post('/v1/client/rewards/{id}/redeem',       [RewardsController::class, 'redeem'],          $client);
$router->get ('/v1/client/contests',                  [ContestsController::class, 'contests'],       $client);
$router->post('/v1/client/contests/{id}/join',        [ContestsController::class, 'join'],           $client);
$router->get ('/v1/client/contests/{id}/leaderboard', [ContestsController::class, 'leaderboard'],    $client);
$router->get ('/v1/client/academy',                   [AcademyController::class, 'list'],            $client);
$router->get ('/v1/client/academy/{id}',              [AcademyController::class, 'lesson'],          $client);
$router->get ('/v1/client/pamm',                      [ClientController::class, 'pamm'],             $client);
$router->post('/v1/client/pamm/request',              [ClientController::class, 'pammRequest'],      $client);
$router->post('/v1/client/kyc',                       [UploadController::class, 'kyc'],              $client);
$router->post('/v1/client/deposits/{id}/receipt',     [UploadController::class, 'depositReceipt'],   $client);
// Per-account trading features
$router->get ('/v1/client/accounts/{login}/history',     [TradingController::class, 'history'],     $client);
$router->get ('/v1/client/accounts/{login}/performance', [TradingController::class, 'performance'], $client);
$router->post('/v1/client/accounts/{login}/password',    [TradingController::class, 'changePassword'], $client);
$router->post('/v1/client/accounts/{login}/leverage',    [TradingController::class, 'leverage'],    $client);
$router->post('/v1/client/accounts/{login}/islamic',     [TradingController::class, 'islamic'],     $client);
// In-app trade terminal (place / close / modify orders) + live quotes
$router->get   ('/v1/client/accounts/{login}/positions',                  [TradeController::class, 'positions'],     $client);
$router->get   ('/v1/client/accounts/{login}/orders',                     [TradeController::class, 'orders'],        $client);
$router->post  ('/v1/client/accounts/{login}/orders',                     [TradeController::class, 'placeOrder'],    $client);
$router->delete('/v1/client/accounts/{login}/orders/{ticket}',            [TradeController::class, 'cancelOrder'],   $client);
$router->post  ('/v1/client/accounts/{login}/positions/{ticket}/close',   [TradeController::class, 'closePosition'], $client);
$router->post  ('/v1/client/accounts/{login}/positions/{ticket}/sltp',    [TradeController::class, 'modifySltp'],    $client);
$router->post  ('/v1/client/accounts/{login}/close-all',                  [TradeController::class, 'closeAll'],      $client);
$router->post  ('/v1/client/accounts/{login}/demo-reset',                 [TradeController::class, 'demoReset'],     $client);
$router->get   ('/v1/client/symbols',                                     [TradeController::class, 'symbols'],       $client);
$router->get   ('/v1/client/symbols/{name}/tick',                         [TradeController::class, 'tick'],          $client);
$router->get   ('/v1/client/symbols/{name}/bars',                         [TradeController::class, 'bars'],          $client);
$router->get   ('/v1/client/symbols/{name}/sessions',                     [TradeController::class, 'sessions'],      $client);
$router->get   ('/v1/client/symbols/{name}',                              [TradeController::class, 'symbolDetail'],  $client);
$router->post  ('/v1/client/ticks',                                       [TradeController::class, 'ticks'],         $client);
// Editable watchlist + price alerts
$router->get   ('/v1/client/watchlists',                                  [MarketController::class, 'watchlists'],   $client);
$router->post  ('/v1/client/watchlists',                                  [MarketController::class, 'createList'],   $client);
$router->delete('/v1/client/watchlists/{name}',                           [MarketController::class, 'deleteList'],   $client);
$router->get   ('/v1/client/watchlist',                                   [MarketController::class, 'watchlist'],    $client);
$router->post  ('/v1/client/watchlist',                                   [MarketController::class, 'addWatch'],     $client);
$router->delete('/v1/client/watchlist/{symbol}',                          [MarketController::class, 'removeWatch'],  $client);
$router->get   ('/v1/client/news',                                        [NewsController::class, 'news'],           $client);
$router->get   ('/v1/client/calendar',                                    [NewsController::class, 'calendar'],       $client);
$router->get   ('/v1/client/signals',                                     [SignalsController::class, 'signals'],     $client);
$router->get   ('/v1/client/sentiment',                                   [SignalsController::class, 'sentiment'],   $client);
$router->get   ('/v1/client/alerts',                                      [MarketController::class, 'alerts'],       $client);
$router->post  ('/v1/client/alerts',                                      [MarketController::class, 'createAlert'],  $client);
$router->delete('/v1/client/alerts/{id}',                                 [MarketController::class, 'deleteAlert'],  $client);
// Security
$router->get ('/v1/client/security',                  [SecurityController::class, 'overview'],        $client);
$router->post('/v1/client/security/2fa/setup',        [SecurityController::class, 'twofaSetup'],      $client);
$router->post('/v1/client/security/2fa/enable',       [SecurityController::class, 'twofaEnable'],     $client);
$router->post('/v1/client/security/2fa/disable',      [SecurityController::class, 'twofaDisable'],    $client);
$router->post('/v1/client/security/sessions/revoke-all', [SecurityController::class, 'revokeSessions'], $client);
// Content + IB depth
$router->get ('/v1/client/documents',                 [ClientController::class, 'documents'],        $client);
$router->get ('/v1/client/referral',                  [ClientController::class, 'referral'],         $client);
$router->get ('/v1/client/announcements',             [ClientController::class, 'announcements'],    $client);
$router->get ('/v1/client/ib/withdrawals',            [ClientController::class, 'ibWithdrawals'],    $client);
$router->post('/v1/client/ib/withdraw',               [ClientController::class, 'ibWithdraw'],       $client);
$router->post('/v1/client/ib/apply',                  [ClientController::class, 'ibApply'],          $client);
$router->get ('/v1/client/ib/links',                  [ClientController::class, 'ibLinks'],          $client);
$router->post('/v1/client/ib/links',                  [ClientController::class, 'ibCreateLink'],     $client);
$router->post('/v1/client/ib/links/{id}/toggle',      [ClientController::class, 'ibToggleLink'],     $client);
$router->get ('/v1/client/ib/rates',                  [ClientController::class, 'ibRates'],          $client);
$router->get ('/v1/client/ib/activity',               [ClientController::class, 'ibActivity'],       $client);
$router->get ('/v1/client/ib/materials',              [ClientController::class, 'ibMaterials'],      $client);
$router->get ('/v1/client/ib/reports',                [ClientController::class, 'ibReports'],        $client);
$router->get ('/v1/client/ib/tree',                   [ClientController::class, 'ibTree'],           $client);
$router->get ('/v1/client/ib/dashboard',              [ClientController::class, 'ibDashboard'],      $client);
$router->get ('/v1/client/ib/ib-clients',             [ClientController::class, 'ibClients'],        $client);
$router->get ('/v1/client/ib/wallet',                 [ClientController::class, 'ibWallet'],         $client);
$router->get ('/v1/client/ib/ib-profile',             [ClientController::class, 'ibProfile'],        $client);
$router->put ('/v1/client/ib/ib-profile',             [ClientController::class, 'ibUpdateProfile'],  $client);
$router->get ('/v1/client/ib/ib-notifications',       [ClientController::class, 'ibNotifications'],  $client);
$router->post('/v1/client/ib/ib-notifications/{id}/read', [ClientController::class, 'ibMarkNotification'], $client);
$router->get ('/v1/client/transfers',                 [ClientController::class, 'transferHistory'],  $client);

// ── IB ──────────────────────────────────────────────────────────────────────────
$router->get ('/v1/ib/dashboard',    [IbController::class, 'dashboard'],        $ib);
$router->get ('/v1/ib/clients',      [IbController::class, 'clients'],          $ib);
$router->get ('/v1/ib/commissions',  [IbController::class, 'commissions'],      $ib);
$router->get ('/v1/ib/wallet',       [IbController::class, 'wallet'],           $ib);
$router->get ('/v1/ib/withdrawals',  [IbController::class, 'withdrawals'],      $ib);
$router->post('/v1/ib/withdrawals',  [IbController::class, 'createWithdrawal'], $ib);
$router->get ('/v1/ib/links',        [IbController::class, 'links'],            $ib);
$router->get ('/v1/ib/network',                 [IbController::class, 'network'],          $ib);
$router->get ('/v1/ib/tree',                    [IbController::class, 'tree'],             $ib);
$router->post('/v1/ib/links',                   [IbController::class, 'createLink'],       $ib);
$router->post('/v1/ib/links/{id}/toggle',       [IbController::class, 'toggleLink'],       $ib);
$router->get ('/v1/ib/rates',                    [IbController::class, 'rates'],            $ib);
$router->get ('/v1/ib/activity',                [IbController::class, 'activity'],         $ib);
$router->get ('/v1/ib/materials',               [IbController::class, 'materials'],        $ib);
$router->get ('/v1/ib/reports',                 [IbController::class, 'reports'],          $ib);
$router->get ('/v1/ib/profile',                 [IbController::class, 'profile'],          $ib);
$router->put ('/v1/ib/profile',                 [IbController::class, 'updateProfile'],    $ib);
$router->get ('/v1/ib/notifications',           [IbController::class, 'notifications'],    $ib);
$router->post('/v1/ib/notifications/{id}/read', [IbController::class, 'markNotification'], $ib);
$router->get ('/v1/ib/calendar',                [NewsController::class, 'calendar'],       $ib);

// ── Admin ─────────────────────────────────────────────────────────────────────
$router->get ('/v1/admin/overview',                  [AdminController::class, 'overview'],          $admin);
$router->get ('/v1/admin/clients',                   [AdminController::class, 'clients'],           $admin);
$router->get ('/v1/admin/deposits',                  [AdminController::class, 'deposits'],          $admin);
$router->post('/v1/admin/deposits/{id}/approve',     [AdminController::class, 'approveDeposit'],    $admin);
$router->post('/v1/admin/deposits/{id}/reject',      [AdminController::class, 'rejectDeposit'],     $admin);
$router->get ('/v1/admin/withdrawals',               [AdminController::class, 'withdrawals'],       $admin);
$router->post('/v1/admin/withdrawals/{id}/approve',  [AdminController::class, 'approveWithdrawal'], $admin);
$router->post('/v1/admin/withdrawals/{id}/reject',   [AdminController::class, 'rejectWithdrawal'],  $admin);
$router->get ('/v1/admin/ibs',                       [AdminController::class, 'ibs'],               $admin);
