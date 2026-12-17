<?php

declare(strict_types=1);

use App\Controllers\AnalyticsController;
use App\Controllers\ActivityPubController;
use App\Controllers\AuthController;
use App\Controllers\BackupController;
use App\Controllers\ChatbotController;
use App\Controllers\ContentPageController;
use App\Controllers\HealthController;
use App\Controllers\HomeController;
use App\Controllers\LlmController;
use App\Controllers\LocaleSettingsController;
use App\Controllers\MediaController;
use App\Controllers\RagController;
use App\Controllers\ProfileController;
use App\Controllers\FederatedCommerceController;
use App\Controllers\FederationController;
use App\Controllers\ThemeController;
use App\Controllers\ExternalContentController;
use App\Controllers\LinkedInIntegrationController;
use App\Controllers\DashboardController;
use App\Controllers\MarketplaceController;
use App\Controllers\PaymentController;
use App\Controllers\PostController;
use App\Controllers\VisitorAuthController;
use App\Controllers\WallCommentController;
use App\Core\Config;
use App\Core\Database;
use App\Core\Http\HttpClient;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Router;
use App\Repositories\AnalyticsEventRepository;
use App\Repositories\AuditEventRepository;
use App\Repositories\AuthTokenRepository;
use App\Repositories\DatabaseBackupRepository;
use App\Repositories\ChatbotSettingsRepository;
use App\Repositories\ChatMessageRepository;
use App\Repositories\ChatSessionRepository;
use App\Repositories\LlmConfigRepository;
use App\Repositories\FollowRepository;
use App\Repositories\NodeKeyRepository;
use App\Repositories\NodeRepository;
use App\Repositories\ProfileRepository;
use App\Repositories\PostRepository;
use App\Repositories\RemoteActorRepository;
use App\Repositories\RemoteNodeRepository;
use App\Repositories\FederatedConnectionRepository;
use App\Repositories\FederatedPostRepository;
use App\Repositories\FederatedPurchaseRepository;
use App\Repositories\ExternalFeedSourceRepository;
use App\Repositories\ExternalAccountRepository;
use App\Repositories\ExternalPostRepository;
use App\Repositories\OrderItemRepository;
use App\Repositories\OrderRepository;
use App\Repositories\PaymentGatewayConfigRepository;
use App\Repositories\PaymentRepository;
use App\Repositories\ProductDigitalAssetRepository;
use App\Repositories\ProductRepository;
use App\Repositories\RagDocumentRepository;
use App\Repositories\RagFaqRepository;
use App\Repositories\RateLimitRepository;
use App\Repositories\TwoFactorRepository;
use App\Repositories\UserRepository;
use App\Repositories\VisitorRepository;
use App\Repositories\VisitorTokenRepository;
use App\Repositories\VisitorWalletRepository;
use App\Repositories\WallCommentRepository;
use App\Services\Auth\AuthService;
use App\Services\Auth\TwoFactorService;
use App\Services\Backup\DatabaseBackupService;
use App\Services\Analytics\AnalyticsService;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\VisitorWalletService;
use App\Services\Dashboard\DashboardService;
use App\Services\Federation\FederationService;
use App\Services\Federation\FediverseDiscoveryService;
use App\Services\Federation\NodeDiscoveryService;
use App\Services\Federation\NodeKeyService;
use App\Services\Federation\SignedRequestSigner;
use App\Services\Federation\SignedRequestVerifier;
use App\Services\Theme\ThemeService;
use App\Services\Llm\LLMConfigService;
use App\Services\Payment\PaymentService;
use App\Services\Profile\ProfileService;
use App\Services\Content\MediaUploadService;
use App\Services\Content\PostService;
use App\Services\Content\WallCommentService;
use App\Services\External\SyncWorker;
use App\Services\External\LinkedInIntegrationService;
use App\Services\Marketplace\FederatedOrderService;
use App\Services\Marketplace\FederatedPurchaseService;
use App\Services\Marketplace\MarketplaceService;
use App\Services\Marketplace\ProductDigitalAssetService;
use App\Services\Marketplace\PurchasedDocumentService;
use App\Services\Document\DocxFooterStamper;
use App\Services\Document\DocxToPdfConverter;
use App\Services\Rag\RagService;
use App\Services\Security\AuditService;
use App\Services\Security\RateLimiter;
use App\Services\Visitor\GoogleOAuthClient;
use App\Services\Visitor\OAuthStateSigner;
use App\Services\Visitor\VisitorAuthService;

$router = new Router();

// Database connections are created lazily inside each closure so that
// routes with no persistence needs (/api/v1/health) never touch the DB.
$buildAuditService = static function (): AuditService {
    return new AuditService(new AuditEventRepository(Database::connection()));
};

$buildTwoFactorService = static function () use ($buildAuditService): TwoFactorService {
    $connection = Database::connection();

    return new TwoFactorService(
        new TwoFactorRepository($connection),
        new UserRepository($connection),
        new AuthTokenRepository($connection),
        $buildAuditService(),
    );
};

$buildAuthService = static function () use ($buildAuditService, $buildTwoFactorService): AuthService {
    $connection = Database::connection();

    return new AuthService(
        new NodeRepository($connection),
        new UserRepository($connection),
        new ProfileRepository($connection),
        new AuthTokenRepository($connection),
        $buildAuditService(),
        $buildTwoFactorService(),
    );
};

$buildProfileService = static function () use ($buildAuditService): ProfileService {
    return new ProfileService(new ProfileRepository(Database::connection()), $buildAuditService());
};

$buildAnalyticsService = static function (): AnalyticsService {
    return new AnalyticsService(new AnalyticsEventRepository(Database::connection()));
};

$buildRateLimiter = static function (): RateLimiter {
    return new RateLimiter(new RateLimitRepository(Database::connection()));
};

$buildThemeService = static function (): ThemeService {
    return new ThemeService(new NodeRepository(Database::connection()), __DIR__ . '/../themes');
};

$buildContentPageController = static function () use ($buildThemeService, $buildAuditService): ContentPageController {
    $connection = Database::connection();

    return new ContentPageController(
        new PostService(
            new PostRepository($connection),
            null,
            null,
            new FederatedPostRepository($connection),
            new NodeRepository($connection),
            new ProfileRepository($connection),
            new ProductRepository($connection),
        ),
        new ProfileService(new ProfileRepository($connection), $buildAuditService()),
        new ExternalPostRepository($connection),
        $buildThemeService(),
    );
};

$buildVisitorAuthService = static function (): VisitorAuthService {
    $connection = Database::connection();

    $googleClient = new GoogleOAuthClient(
        Config::get('GOOGLE_CLIENT_ID', ''),
        Config::get('GOOGLE_CLIENT_SECRET', ''),
    );

    return new VisitorAuthService(
        $googleClient,
        new VisitorRepository($connection),
        new VisitorTokenRepository($connection),
    );
};

$buildVisitorAuthController = static function () use ($buildVisitorAuthService, $buildAuditService): VisitorAuthController {
    $connection = Database::connection();
    $stateSigner = new OAuthStateSigner(Config::get('APP_KEY', ''));

    return new VisitorAuthController(
        new ProfileService(new ProfileRepository($connection), $buildAuditService()),
        $buildVisitorAuthService(),
        $stateSigner,
    );
};

$buildWallCommentController = static function () use ($buildAuthService, $buildVisitorAuthService, $buildRateLimiter, $buildAuditService): WallCommentController {
    $connection = Database::connection();

    return new WallCommentController(
        $buildAuthService(),
        $buildVisitorAuthService(),
        new ProfileService(new ProfileRepository($connection), $buildAuditService()),
        new WallCommentService(new WallCommentRepository($connection), $buildAuditService()),
        $buildRateLimiter(),
    );
};

$mediaStorageDirectory = dirname(__DIR__) . '/storage/media';
$productAssetStorageDirectory = dirname(__DIR__) . '/storage/products';

$buildMediaController = static function () use ($buildAuthService, $mediaStorageDirectory): MediaController {
    return new MediaController($buildAuthService(), new MediaUploadService($mediaStorageDirectory));
};

$buildLlmController = static function () use ($buildAuthService, $mediaStorageDirectory, $buildRateLimiter, $buildAuditService): LlmController {
    $connection = Database::connection();

    return new LlmController(
        $buildAuthService(),
        new LLMConfigService(
            new LlmConfigRepository($connection),
            new MediaUploadService($mediaStorageDirectory),
            $buildRateLimiter(),
        ),
        $buildAuditService(),
    );
};

$buildRagController = static function () use ($buildAuthService, $buildRateLimiter): RagController {
    $connection = Database::connection();

    return new RagController(
        $buildAuthService(),
        new RagService(
            new RagDocumentRepository($connection),
            new RagFaqRepository($connection),
            new LlmConfigRepository($connection),
            $buildRateLimiter(),
        ),
    );
};

$buildPaymentService = static function (): PaymentService {
    $connection = Database::connection();

    return new PaymentService(
        payments: new PaymentRepository($connection),
        gatewayConfigs: new PaymentGatewayConfigRepository($connection),
    );
};

$buildMarketplaceService = static function () use ($buildPaymentService): MarketplaceService {
    $connection = Database::connection();

    return new MarketplaceService(
        new ProductRepository($connection),
        new OrderRepository($connection),
        new OrderItemRepository($connection),
        $buildPaymentService(),
        new NodeRepository($connection),
        new ProductDigitalAssetRepository($connection),
    );
};

$buildVisitorWalletService = static function () use ($buildPaymentService): VisitorWalletService {
    $connection = Database::connection();

    return new VisitorWalletService(
        new VisitorWalletRepository($connection),
        new VisitorRepository($connection),
        $buildPaymentService(),
        new NodeRepository($connection),
    );
};

$buildChatbotService = static function (): ChatbotService {
    $connection = Database::connection();

    return new ChatbotService(
        new ChatbotSettingsRepository($connection),
        new VisitorWalletRepository($connection),
        new ChatSessionRepository($connection),
        new ChatMessageRepository($connection),
        new RagFaqRepository($connection),
        new LlmConfigRepository($connection),
    );
};

$buildChatbotController = static function () use ($buildAuthService, $buildVisitorAuthService, $buildChatbotService, $buildVisitorWalletService, $buildAuditService): ChatbotController {
    $connection = Database::connection();

    return new ChatbotController(
        $buildAuthService(),
        new ProfileService(new ProfileRepository($connection), $buildAuditService()),
        $buildVisitorAuthService(),
        $buildChatbotService(),
        $buildVisitorWalletService(),
        $buildAuditService(),
    );
};

$buildPaymentController = static function () use ($buildAuthService, $buildPaymentService, $buildMarketplaceService, $buildVisitorWalletService, $buildAuditService): PaymentController {
    return new PaymentController(
        $buildAuthService(),
        $buildPaymentService(),
        $buildMarketplaceService(),
        $buildVisitorWalletService(),
        $buildAuditService(),
    );
};
$buildFederationService = static function (): FederationService {
    $connection = Database::connection();

    return new FederationService(
        new FederatedConnectionRepository($connection),
        new RemoteActorRepository($connection),
        new RemoteNodeRepository($connection),
        new FederatedPostRepository($connection),
        new ProfileRepository($connection),
    );
};

$buildFediverseDiscoveryService = static function () use ($buildRateLimiter): FediverseDiscoveryService {
    $connection = Database::connection();
    $actors = new RemoteActorRepository($connection);
    $http = new HttpClient();

    return new FediverseDiscoveryService(
        new NodeDiscoveryService(
            new RemoteNodeRepository($connection),
            $actors,
            $http,
            new NodeKeyService(new NodeKeyRepository($connection)),
            new NodeRepository($connection),
            new ProfileRepository($connection),
        ),
        new FollowRepository($connection),
        $actors,
        $http,
        $buildRateLimiter(),
    );
};

$buildFederationController = static function () use ($buildAuthService, $buildFederationService, $buildAuditService, $buildFediverseDiscoveryService): FederationController {
    return new FederationController($buildAuthService(), $buildFederationService(), $buildAuditService(), $buildFediverseDiscoveryService());
};

$buildPostController = static function () use ($buildAuthService, $buildAnalyticsService, $buildFederationService, $buildAuditService): PostController {
    $connection = Database::connection();
    return new PostController(
        $buildAuthService(),
        new PostService(
            new PostRepository($connection),
            null,
            $buildAuditService(),
            new FederatedPostRepository($connection),
            new NodeRepository($connection),
            new ProfileRepository($connection),
            new ProductRepository($connection),
        ),
        $buildAnalyticsService(),
        $buildFederationService(),
    );
};

$buildActivityPubController = static function () use ($buildFederationService, $buildAuditService): ActivityPubController {
    $connection = Database::connection();

    return new ActivityPubController(
        new ProfileService(new ProfileRepository($connection), $buildAuditService()),
        new NodeKeyService(new NodeKeyRepository($connection)),
        $buildFederationService(),
        new PostRepository($connection),
    );
};

$buildThemeController = static function () use ($buildAuthService, $buildThemeService): ThemeController {
    return new ThemeController($buildAuthService(), $buildThemeService());
};

$buildDashboardController = static function () use ($buildAuthService, $buildFederationService, $buildAnalyticsService): DashboardController {
    $connection = Database::connection();

    return new DashboardController(
        $buildAuthService(),
        new DashboardService(
            new NodeRepository($connection),
            new PostRepository($connection),
            new ExternalPostRepository($connection),
            new FederatedPostRepository($connection),
            new ProductRepository($connection),
            new OrderRepository($connection),
            new PaymentRepository($connection),
            $buildFederationService(),
            new AuditEventRepository($connection),
            $buildAnalyticsService(),
        ),
    );
};

$buildBackupController = static function () use ($buildAuthService, $buildAuditService, $buildRateLimiter): BackupController {
    return new BackupController(
        $buildAuthService(),
        DatabaseBackupService::fromConfig(new DatabaseBackupRepository(Database::connection()), $buildAuditService()),
        $buildRateLimiter(),
    );
};

$buildAnalyticsController = static function () use ($buildAuthService, $buildProfileService, $buildAnalyticsService, $buildRateLimiter): AnalyticsController {
    return new AnalyticsController($buildAuthService(), $buildProfileService(), $buildAnalyticsService(), $buildRateLimiter(), new NodeRepository(Database::connection()));
};
$buildMarketplaceController = static function () use ($buildAuthService, $buildAnalyticsService, $buildMarketplaceService, $buildVisitorAuthService, $productAssetStorageDirectory, $buildFederationService, $buildAuditService): MarketplaceController {
    $connection = Database::connection();
    return new MarketplaceController(
        $buildAuthService(),
        $buildMarketplaceService(),
        $buildAnalyticsService(),
        new ProfileService(new ProfileRepository($connection), $buildAuditService()),
        $buildVisitorAuthService(),
        new ProductDigitalAssetService(
            new ProductRepository($connection),
            new ProductDigitalAssetRepository($connection),
            $productAssetStorageDirectory,
        ),
        $buildFederationService(),
        new PurchasedDocumentService(
            $connection,
            new ProductDigitalAssetService(new ProductRepository($connection), new ProductDigitalAssetRepository($connection), $productAssetStorageDirectory),
            new DocxFooterStamper(),
            new DocxToPdfConverter(),
            dirname(__DIR__) . '/storage/purchases',
        ),
    );
};
// Node-to-node orders (FEDERATION-CONCEPT §11b): seller side (signed
// requests from other nodes) and buyer side (this node's owner).
$buildFederatedCommerceController = static function (bool $owner) use ($buildRateLimiter, $buildMarketplaceService, $buildAuditService, $buildAuthService, $productAssetStorageDirectory): FederatedCommerceController {
    $connection = Database::connection();
    $keys = new NodeKeyService(new NodeKeyRepository($connection));
    $profiles = new ProfileRepository($connection);
    if ($owner) {
        return new FederatedCommerceController(
            $buildRateLimiter(),
            new NodeRepository($connection),
            null,
            $buildAuthService(),
            new FederatedPurchaseService(
                new FederatedPostRepository($connection),
                new FederatedPurchaseRepository($connection),
                new SignedRequestSigner($keys, $profiles),
                new HttpClient(),
                $buildAuditService(),
            ),
        );
    }

    $remoteNodes = new RemoteNodeRepository($connection);
    $discovery = new NodeDiscoveryService($remoteNodes, new RemoteActorRepository($connection), new HttpClient(), $keys, new NodeRepository($connection), $profiles);

    return new FederatedCommerceController(
        $buildRateLimiter(),
        new NodeRepository($connection),
        new FederatedOrderService(
            $buildMarketplaceService(),
            new OrderRepository($connection),
            new OrderItemRepository($connection),
            new ProductRepository($connection),
            $remoteNodes,
            new SignedRequestVerifier($discovery, $keys),
            new ProductDigitalAssetService(new ProductRepository($connection), new ProductDigitalAssetRepository($connection), $productAssetStorageDirectory),
            $buildAuditService(),
        ),
    );
};

$buildExternalContentController = static function () use ($buildAuthService): ExternalContentController {
    $connection = Database::connection();
    return new ExternalContentController(
        $buildAuthService(),
        new SyncWorker(
            new ExternalFeedSourceRepository($connection),
            new ExternalPostRepository($connection),
        ),
        new ExternalFeedSourceRepository($connection),
        new ExternalPostRepository($connection),
    );
};
$buildLinkedInIntegrationController = static function () use ($buildAuthService): LinkedInIntegrationController {
    $connection=Database::connection();$accounts=new ExternalAccountRepository($connection);
    return new LinkedInIntegrationController($buildAuthService(),new LinkedInIntegrationService($accounts,new ExternalFeedSourceRepository($connection)),$accounts,new OAuthStateSigner((string)Config::get('APP_KEY','')));
};

$router->get('/', function (Request $request, array $params) use ($buildContentPageController): Response {
    $connection = Database::connection();

    $home = new HomeController(
        new NodeRepository($connection),
        new ProfileRepository($connection),
        $buildContentPageController(),
    );

    return Response::html($home->index());
});

$router->get('/timeline', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->timeline($request->query));
});

$router->get('/@{handle}', function (Request $request, array $params) use ($buildContentPageController, $buildActivityPubController): Response {
    $accept = (string) ($request->header('accept') ?? '');
    if (str_contains($accept, 'application/activity+json') || str_contains($accept, 'application/ld+json')) {
        return $buildActivityPubController()->actor($params);
    }

    return Response::html($buildContentPageController()->profile($params['handle'], $request->query));
});

$router->post('/@{handle}/inbox', function (Request $request, array $params) use ($buildActivityPubController): Response {
    return $buildActivityPubController()->inbox($request, $params);
});

$router->get('/@{handle}/followers', function (Request $request, array $params) use ($buildActivityPubController): Response {
    return $buildActivityPubController()->followers($params);
});

$router->get('/@{handle}/following', function (Request $request, array $params) use ($buildActivityPubController): Response {
    return $buildActivityPubController()->following($params);
});

$router->get('/@{handle}/outbox', function (Request $request, array $params) use ($buildActivityPubController): Response {
    return $buildActivityPubController()->outbox($params);
});

$router->get('/.well-known/webfinger', function (Request $request, array $params) use ($buildActivityPubController): Response {
    return $buildActivityPubController()->webfinger($request);
});

$router->get('/posts/{postId}', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->post($params['postId']));
});

$router->get('/about', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->about());
});
$router->get('/payment/thank-you', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->paymentThankYou());
});
$router->get('/about-me', function (Request $request, array $params) use ($buildContentPageController): Response {
    $connection = Database::connection();
    $home = new HomeController(new NodeRepository($connection), new ProfileRepository($connection), $buildContentPageController());
    return Response::html($home->aboutMe());
});
$router->get('/youtube', function (Request $request, array $params) use ($buildContentPageController): Response {
    $connection = Database::connection();
    $home = new HomeController(new NodeRepository($connection), new ProfileRepository($connection), $buildContentPageController());
    return Response::html($home->youtube());
});
$router->get('/coretan', function (Request $request, array $params) use ($buildContentPageController): Response {
    $connection = Database::connection();
    $home = new HomeController(new NodeRepository($connection), new ProfileRepository($connection), $buildContentPageController());
    return Response::html($home->wallCoretan());
});
$router->get('/shop', function (Request $request, array $params) use ($buildContentPageController): Response {
    $connection = Database::connection();
    $home = new HomeController(new NodeRepository($connection), new ProfileRepository($connection), $buildContentPageController());
    return Response::html($home->shop());
});
$router->get('/shop/{productId}', function (Request $request, array $params) use ($buildContentPageController): Response {
    $connection = Database::connection();
    $home = new HomeController(new NodeRepository($connection), new ProfileRepository($connection), $buildContentPageController());
    return Response::html($home->product($params['productId']));
});
$router->get('/dashboard/posts', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->editor());
});

$router->get('/dashboard/posts/list', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->postsList());
});

$router->get('/dashboard/integrations', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->integrations());
});

$router->get('/dashboard/settings', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->settings());
});
$router->get('/dashboard/about-me', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->aboutMeManager());
});
$router->get('/dashboard/coretan', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->wallCoretanManager());
});

$router->get('/dashboard/rag', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->ragManager());
});

$router->get('/dashboard/federation', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->federationManager());
});

$router->get('/dashboard/products', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->productsManager());
});

$router->get('/dashboard/orders', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->ordersManager());
});

$router->get('/dashboard/purchases', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->purchasesManager());
});

$router->get('/dashboard/analytics', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->analyticsManager());
});

$router->get('/dashboard/payments', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->paymentsManager());
});

$router->get('/dashboard/themes', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->themeManager());
});

$router->get('/dashboard/backups', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->backupsManager());
});

$router->get('/dashboard', function (Request $request, array $params) use ($buildContentPageController): Response {
    return Response::html($buildContentPageController()->dashboardOverview());
});

$router->get('/api/v1/health', function (Request $request, array $params): Response {
    return (new HealthController())->show();
});

$router->post('/api/v1/auth/register', function (Request $request, array $params) use ($buildAuthService, $buildRateLimiter): Response {
    return (new AuthController($buildAuthService(), $buildRateLimiter()))->register($request);
});

$router->post('/api/v1/auth/login', function (Request $request, array $params) use ($buildAuthService, $buildRateLimiter): Response {
    return (new AuthController($buildAuthService(), $buildRateLimiter()))->login($request);
});

$router->post('/api/v1/auth/logout', function (Request $request, array $params) use ($buildAuthService, $buildRateLimiter): Response {
    return (new AuthController($buildAuthService(), $buildRateLimiter()))->logout($request);
});

$router->get('/api/v1/me', function (Request $request, array $params) use ($buildAuthService, $buildRateLimiter): Response {
    return (new AuthController($buildAuthService(), $buildRateLimiter()))->me($request);
});

$router->get('/api/v1/me/locale-settings', function (Request $request, array $params) use ($buildAuthService, $buildAuditService): Response {
    return (new LocaleSettingsController($buildAuthService(), new NodeRepository(Database::connection()), $buildAuditService()))->show($request);
});

$router->patch('/api/v1/me/locale-settings', function (Request $request, array $params) use ($buildAuthService, $buildAuditService): Response {
    return (new LocaleSettingsController($buildAuthService(), new NodeRepository(Database::connection()), $buildAuditService()))->update($request);
});

$router->get('/api/v1/me/sessions', function (Request $request, array $params) use ($buildAuthService, $buildRateLimiter): Response {
    return (new AuthController($buildAuthService(), $buildRateLimiter()))->sessions($request);
});

$router->post('/api/v1/me/sessions/revoke-others', function (Request $request, array $params) use ($buildAuthService, $buildRateLimiter): Response {
    return (new AuthController($buildAuthService(), $buildRateLimiter()))->revokeOtherSessions($request);
});

$router->delete('/api/v1/me/sessions/{sessionId}', function (Request $request, array $params) use ($buildAuthService, $buildRateLimiter): Response {
    return (new AuthController($buildAuthService(), $buildRateLimiter()))->revokeSession($request, $params);
});

$router->post('/api/v1/me/password', function (Request $request, array $params) use ($buildAuthService, $buildRateLimiter): Response {
    return (new AuthController($buildAuthService(), $buildRateLimiter()))->changePassword($request);
});

$router->post('/api/v1/auth/login/verify', function (Request $request, array $params) use ($buildAuthService, $buildRateLimiter): Response {
    return (new AuthController($buildAuthService(), $buildRateLimiter()))->verifyLogin($request);
});

$router->get('/api/v1/me/2fa', function (Request $request, array $params) use ($buildAuthService, $buildRateLimiter, $buildTwoFactorService): Response {
    return (new AuthController($buildAuthService(), $buildRateLimiter(), $buildTwoFactorService()))->twoFactorStatus($request);
});

$router->post('/api/v1/me/2fa/setup', function (Request $request, array $params) use ($buildAuthService, $buildRateLimiter, $buildTwoFactorService): Response {
    return (new AuthController($buildAuthService(), $buildRateLimiter(), $buildTwoFactorService()))->twoFactorSetup($request);
});

$router->post('/api/v1/me/2fa/confirm', function (Request $request, array $params) use ($buildAuthService, $buildRateLimiter, $buildTwoFactorService): Response {
    return (new AuthController($buildAuthService(), $buildRateLimiter(), $buildTwoFactorService()))->twoFactorConfirm($request);
});

$router->post('/api/v1/me/2fa/disable', function (Request $request, array $params) use ($buildAuthService, $buildRateLimiter, $buildTwoFactorService): Response {
    return (new AuthController($buildAuthService(), $buildRateLimiter(), $buildTwoFactorService()))->twoFactorDisable($request);
});

$router->post('/api/v1/me/2fa/recovery-codes', function (Request $request, array $params) use ($buildAuthService, $buildRateLimiter, $buildTwoFactorService): Response {
    return (new AuthController($buildAuthService(), $buildRateLimiter(), $buildTwoFactorService()))->twoFactorRecoveryCodes($request);
});

$router->get('/api/v1/profiles/{handle}', function (Request $request, array $params) use ($buildAuthService, $buildProfileService, $buildAnalyticsService): Response {
    return (new ProfileController($buildAuthService(), $buildProfileService(), $buildAnalyticsService()))->show($request, $params);
});

$router->patch('/api/v1/me/profile', function (Request $request, array $params) use ($buildAuthService, $buildProfileService): Response {
    return (new ProfileController($buildAuthService(), $buildProfileService()))->update($request);
});

$router->get('/api/v1/posts', function (Request $request, array $params) use ($buildPostController): Response {
    return $buildPostController()->index($request);
});

$router->get('/api/v1/me/posts', function (Request $request, array $params) use ($buildPostController): Response {
    return $buildPostController()->myPosts($request);
});

$router->post('/api/v1/posts', function (Request $request, array $params) use ($buildPostController): Response {
    return $buildPostController()->create($request);
});

$router->get('/api/v1/posts/{postId}', function (Request $request, array $params) use ($buildPostController): Response {
    return $buildPostController()->show($request, $params);
});

$router->patch('/api/v1/posts/{postId}', function (Request $request, array $params) use ($buildPostController): Response {
    return $buildPostController()->update($request, $params);
});

$router->delete('/api/v1/posts/{postId}', function (Request $request, array $params) use ($buildPostController): Response {
    return $buildPostController()->delete($request, $params);
});

$router->get('/api/v1/timeline', function (Request $request, array $params) use ($buildPostController): Response {
    return $buildPostController()->index($request);
});

$router->get('/api/v1/profiles/{handle}/visitor-auth/google/redirect', function (Request $request, array $params) use ($buildVisitorAuthController): Response {
    return $buildVisitorAuthController()->redirect($request, $params);
});

$router->get('/api/v1/profiles/{handle}/visitor-auth/google/callback', function (Request $request, array $params) use ($buildVisitorAuthController): Response {
    return $buildVisitorAuthController()->callback($request, $params);
});

$router->get('/api/v1/profiles/{handle}/wall/comments', function (Request $request, array $params) use ($buildWallCommentController): Response {
    return $buildWallCommentController()->index($request, $params);
});

$router->post('/api/v1/profiles/{handle}/wall/comments', function (Request $request, array $params) use ($buildWallCommentController): Response {
    return $buildWallCommentController()->create($request, $params);
});

$router->delete('/api/v1/me/wall/comments/{commentId}', function (Request $request, array $params) use ($buildWallCommentController): Response {
    return $buildWallCommentController()->delete($request, $params);
});

$router->post('/api/v1/me/wall/comments/{commentId}/reply', function (Request $request, array $params) use ($buildWallCommentController): Response {
    return $buildWallCommentController()->reply($request, $params);
});

$router->post('/api/v1/me/media', function (Request $request, array $params) use ($buildMediaController): Response {
    return $buildMediaController()->upload($request);
});

$router->get('/api/v1/media/{key}', function (Request $request, array $params) use ($buildMediaController): Response {
    return $buildMediaController()->show($params);
});

$router->post('/api/v1/payments/webhook/{gateway}', function (Request $request, array $params) use ($buildPaymentController): Response {
    return $buildPaymentController()->webhook($request, $params);
});

$router->get('/api/v1/me/dashboard/overview', function (Request $request, array $params) use ($buildDashboardController): Response {
    return $buildDashboardController()->overview($request);
});

$router->get('/api/v1/me/dashboard/payments', function (Request $request, array $params) use ($buildPaymentController): Response {
    return $buildPaymentController()->summary($request);
});

$router->get('/api/v1/me/payments/pending', function (Request $request, array $params) use ($buildPaymentController): Response {
    return $buildPaymentController()->listPending($request);
});

$router->post('/api/v1/me/payments/{uuid}/confirm', function (Request $request, array $params) use ($buildPaymentController): Response {
    return $buildPaymentController()->confirmPayment($request, $params);
});

$router->post('/api/v1/me/payments/{uuid}/cancel', function (Request $request, array $params) use ($buildPaymentController): Response {
    return $buildPaymentController()->cancelPayment($request, $params);
});

$router->post('/api/v1/me/payments/{uuid}/refund', function (Request $request, array $params) use ($buildPaymentController): Response {
    return $buildPaymentController()->refundPayment($request, $params);
});

$router->post('/api/v1/me/payments/reconcile', function (Request $request, array $params) use ($buildPaymentController): Response {
    return $buildPaymentController()->reconcile($request);
});

$router->get('/api/v1/me/payment-gateways', function (Request $request, array $params) use ($buildPaymentController): Response {
    return $buildPaymentController()->listGateways($request);
});

$router->patch('/api/v1/me/payment-gateways/{code}', function (Request $request, array $params) use ($buildPaymentController): Response {
    return $buildPaymentController()->updateGateway($request, $params);
});

$router->put('/api/v1/me/payment-gateways/{code}/activate', function (Request $request, array $params) use ($buildPaymentController): Response {
    return $buildPaymentController()->activateGateway($request, $params);
});

$router->get('/api/v1/me/llm-config', function (Request $request, array $params) use ($buildLlmController): Response {
    return $buildLlmController()->getSettings($request);
});

$router->patch('/api/v1/me/llm-config', function (Request $request, array $params) use ($buildLlmController): Response {
    return $buildLlmController()->updateSettings($request);
});

$router->post('/api/v1/me/llm-config/describe-image', function (Request $request, array $params) use ($buildLlmController): Response {
    return $buildLlmController()->describeImage($request);
});

$router->post('/api/v1/me/rag/documents', function (Request $request, array $params) use ($buildRagController): Response {
    return $buildRagController()->uploadDocument($request);
});

$router->get('/api/v1/me/rag/documents', function (Request $request, array $params) use ($buildRagController): Response {
    return $buildRagController()->listDocuments($request);
});

$router->delete('/api/v1/me/rag/documents/{documentId}', function (Request $request, array $params) use ($buildRagController): Response {
    return $buildRagController()->deleteDocument($request, $params);
});

$router->get('/api/v1/me/rag/documents/{documentId}/faqs', function (Request $request, array $params) use ($buildRagController): Response {
    return $buildRagController()->listFaqs($request, $params);
});

$router->post('/api/v1/me/rag/documents/{documentId}/faqs/generate', function (Request $request, array $params) use ($buildRagController): Response {
    return $buildRagController()->generateFaqs($request, $params);
});

$router->patch('/api/v1/me/rag/faqs/{faqId}', function (Request $request, array $params) use ($buildRagController): Response {
    return $buildRagController()->updateFaq($request, $params);
});

$router->delete('/api/v1/me/rag/faqs/{faqId}', function (Request $request, array $params) use ($buildRagController): Response {
    return $buildRagController()->deleteFaq($request, $params);
});

// ---- Chatbot: owner-facing settings and visitor deposit management ----

$router->get('/api/v1/me/chatbot-settings', function (Request $request, array $params) use ($buildChatbotController): Response {
    return $buildChatbotController()->getSettings($request);
});

$router->patch('/api/v1/me/chatbot-settings', function (Request $request, array $params) use ($buildChatbotController): Response {
    return $buildChatbotController()->updateSettings($request);
});

$router->get('/api/v1/me/visitors', function (Request $request, array $params) use ($buildChatbotController): Response {
    return $buildChatbotController()->listVisitors($request);
});

$router->post('/api/v1/me/visitors/{visitorId}/wallet/grant', function (Request $request, array $params) use ($buildChatbotController): Response {
    return $buildChatbotController()->grantDeposit($request, $params);
});

$router->get('/api/v1/me/chatbot-sessions', function (Request $request, array $params) use ($buildChatbotController): Response {
    return $buildChatbotController()->listSessions($request);
});

$router->get('/api/v1/me/chatbot-sessions/{sessionId}/messages', function (Request $request, array $params) use ($buildChatbotController): Response {
    return $buildChatbotController()->getSessionMessages($request, $params);
});

// ---- Chatbot: visitor-facing ----

$router->get('/api/v1/profiles/{handle}/chatbot/settings', function (Request $request, array $params) use ($buildChatbotController): Response {
    return $buildChatbotController()->publicSettings($request, $params);
});

$router->get('/api/v1/profiles/{handle}/wallet', function (Request $request, array $params) use ($buildChatbotController): Response {
    return $buildChatbotController()->getWallet($request, $params);
});

$router->post('/api/v1/profiles/{handle}/wallet/topup', function (Request $request, array $params) use ($buildChatbotController): Response {
    return $buildChatbotController()->topUp($request, $params);
});

$router->post('/api/v1/profiles/{handle}/chatbot/messages', function (Request $request, array $params) use ($buildChatbotController): Response {
    return $buildChatbotController()->ask($request, $params);
});

$router->get('/api/v1/me/backups', function (Request $request, array $params) use ($buildBackupController): Response {
    return $buildBackupController()->index($request);
});

$router->post('/api/v1/me/backups', function (Request $request, array $params) use ($buildBackupController): Response {
    return $buildBackupController()->create($request);
});

$router->get('/api/v1/me/backups/{backupId}/download', function (Request $request, array $params) use ($buildBackupController): Response {
    return $buildBackupController()->download($request, $params);
});

$router->post('/api/v1/me/backups/{backupId}/verify', function (Request $request, array $params) use ($buildBackupController): Response {
    return $buildBackupController()->verify($request, $params);
});

$router->delete('/api/v1/me/backups/{backupId}', function (Request $request, array $params) use ($buildBackupController): Response {
    return $buildBackupController()->delete($request, $params);
});

$router->get('/api/v1/me/dashboard/analytics', function (Request $request, array $params) use ($buildAnalyticsController): Response {
    return $buildAnalyticsController()->summary($request);
});

$router->get('/api/v1/me/analytics', function (Request $request, array $params) use ($buildAnalyticsController): Response {
    return $buildAnalyticsController()->report($request);
});

$router->post('/api/v1/track/outbound-click', function (Request $request, array $params) use ($buildAnalyticsController): Response {
    return $buildAnalyticsController()->trackOutboundClickForNode($request);
});

$router->post('/api/v1/profiles/{handle}/track/outbound-click', function (Request $request, array $params) use ($buildAnalyticsController): Response {
    return $buildAnalyticsController()->trackOutboundClick($request, $params);
});

$router->get('/api/v1/profiles/{handle}/federated-connections', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->listPublicByHandle($request, $params);
});

$router->get('/api/v1/me/federated-connections', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->listOwnConnections($request);
});

$router->patch('/api/v1/me/federated-connections/{connectionId}', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->updateConnection($request, $params);
});

$router->get('/api/v1/me/federation/summary', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->summary($request);
});

$router->patch('/api/v1/me/federation/capabilities', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->updateCapabilities($request);
});

$router->get('/api/v1/me/federation/remote-nodes', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->listRemoteNodes($request);
});

$router->patch('/api/v1/me/federation/remote-nodes/{domain}/trust', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->updateRemoteNodeTrust($request, $params);
});

$router->post('/api/v1/me/federation/discover', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->discoverRemoteNode($request, $params);
});

$router->get('/api/v1/me/federation/discover/lookup', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->discoverLookup($request);
});

$router->get('/api/v1/me/federation/discover/suggestions', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->discoverSuggestions($request);
});

$router->get('/api/v1/me/federation/discover/directory', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->discoverDirectory($request);
});

$router->get('/api/v1/me/federation/discover/hashtag', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->discoverHashtag($request);
});

$router->get('/api/v1/federation/capability', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->capability($request);
});

$router->post('/api/v1/federation/ensure-key', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->ensureKey($request);
});

$router->post('/api/v1/federation/outbox', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->outbox($request);
});
$router->get('/api/v1/external/posts', function (Request $request, array $params) use ($buildExternalContentController): Response {
    return $buildExternalContentController()->listExternalPosts($request);
});
$router->get('/api/v1/me/integrations/linkedin', function(Request $request,array $params)use($buildLinkedInIntegrationController):Response{return $buildLinkedInIntegrationController()->status($request);});
$router->post('/api/v1/me/integrations/linkedin/authorize', function(Request $request,array $params)use($buildLinkedInIntegrationController):Response{return $buildLinkedInIntegrationController()->authorize($request);});
$router->get('/api/v1/integrations/linkedin/callback', function(Request $request,array $params)use($buildLinkedInIntegrationController):Response{return $buildLinkedInIntegrationController()->callback($request);});
$router->delete('/api/v1/me/integrations/linkedin/{accountId}', function(Request $request,array $params)use($buildLinkedInIntegrationController):Response{return $buildLinkedInIntegrationController()->disconnect($request,$params);});

$router->get('/api/v1/me/feed-sources', function (Request $request, array $params) use ($buildExternalContentController): Response {
    return $buildExternalContentController()->listFeedSources($request);
});

$router->post('/api/v1/me/feed-sources', function (Request $request, array $params) use ($buildExternalContentController): Response {
    return $buildExternalContentController()->addFeedSource($request);
});

$router->delete('/api/v1/me/feed-sources/{sourceId}', function (Request $request, array $params) use ($buildExternalContentController): Response {
    return $buildExternalContentController()->deleteFeedSource($request, $params);
});

$router->post('/api/v1/me/sync', function (Request $request, array $params) use ($buildExternalContentController): Response {
    return $buildExternalContentController()->triggerSync($request);
});

$router->get('/api/v1/me/external/stats', function (Request $request, array $params) use ($buildExternalContentController): Response {
    return $buildExternalContentController()->stats($request);
});
$router->get('/api/v1/products', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->listProducts($request);
});

$router->post('/api/v1/products', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->createProduct($request);
});

$router->get('/api/v1/products/{productId}', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->showProduct($request, $params);
});

$router->patch('/api/v1/products/{productId}', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->updateProduct($request, $params);
});

$router->post('/api/v1/federation/orders', function (Request $request, array $params) use ($buildFederatedCommerceController): Response {
    return $buildFederatedCommerceController(false)->receiveOrder($request);
});

$router->get('/api/v1/federation/orders/{orderId}', function (Request $request, array $params) use ($buildFederatedCommerceController): Response {
    return $buildFederatedCommerceController(false)->orderStatus($request, $params);
});

$router->get('/api/v1/federation/orders/{orderId}/downloads/{productId}/{kind}', function (Request $request, array $params) use ($buildFederatedCommerceController): Response {
    return $buildFederatedCommerceController(false)->download($request, $params);
});

$router->get('/api/v1/me/fediverse-shop', function (Request $request, array $params) use ($buildFederatedCommerceController): Response {
    return $buildFederatedCommerceController(true)->shop($request);
});

$router->get('/api/v1/me/purchases', function (Request $request, array $params) use ($buildFederatedCommerceController): Response {
    return $buildFederatedCommerceController(true)->listPurchases($request);
});

$router->post('/api/v1/me/purchases', function (Request $request, array $params) use ($buildFederatedCommerceController): Response {
    return $buildFederatedCommerceController(true)->placePurchase($request);
});

$router->post('/api/v1/me/purchases/{purchaseId}/refresh', function (Request $request, array $params) use ($buildFederatedCommerceController): Response {
    return $buildFederatedCommerceController(true)->refreshPurchase($request, $params);
});

$router->get('/api/v1/orders', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->listOrders($request);
});

$router->post('/api/v1/orders', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->createOrder($request);
});

$router->get('/api/v1/orders/{orderId}', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->showOrder($request, $params);
});

$router->patch('/api/v1/orders/{orderId}/status', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->updateOrderStatus($request, $params);
});

$router->post('/api/v1/profiles/{handle}/orders', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->checkout($request, $params);
});

$router->get('/api/v1/profiles/{handle}/products', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->listPublicProducts($request, $params);
});

$router->get('/api/v1/products/{productId}/download', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->getDigitalDownload($request, $params);
});

$router->get('/api/v1/products/{productId}/free-pdf', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->downloadFreePdf($request, $params);
});

$router->get('/api/v1/me/document-converter', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->documentConverterStatus($request);
});

$router->get('/api/v1/me/products/{productId}/digital-assets', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->listDigitalAssets($request, $params);
});

$router->post('/api/v1/me/products/{productId}/digital-assets', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->uploadDigitalAsset($request, $params);
});

$router->get('/api/v1/products/{productId}/digital-assets/{kind}/download', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->downloadDigitalAsset($request, $params);
});

$router->get('/api/v1/products/{productId}/digital-assets/{kind}/file', function (Request $request, array $params) use ($buildMarketplaceController): Response {
    return $buildMarketplaceController()->downloadDigitalAssetByLink($request, $params);
});
$router->post('/api/v1/federation/send-follow', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->sendFollow($request);
});

$router->post('/api/v1/federation/send-undo', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->sendUndo($request);
});

$router->post('/api/v1/federation/send-block', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->sendBlock($request);
});

$router->post('/api/v1/federation/process-follow', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->processFollow($request);
});

$router->get('/api/v1/me/federation/follow-requests', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->listFollowRequests($request);
});
$router->post('/api/v1/me/federation/follow-requests/{followId}/approve', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->approveFollowRequest($request, $params);
});
$router->post('/api/v1/me/federation/follow-requests/{followId}/reject', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->rejectFollowRequest($request, $params);
});

$router->get('/api/v1/me/themes', function (Request $request, array $params) use ($buildThemeController): Response {
    return $buildThemeController()->list($request);
});
$router->patch('/api/v1/me/theme', function (Request $request, array $params) use ($buildThemeController): Response {
    return $buildThemeController()->update($request);
});
$router->get('/themes/{slug}/assets/{file}', function (Request $request, array $params) use ($buildThemeController): Response {
    return $buildThemeController()->asset($request, $params);
});

$router->post('/api/v1/federation/process-undo', function (Request $request, array $params) use ($buildFederationController): Response {
    return $buildFederationController()->processUndo($request);
});
return $router;
