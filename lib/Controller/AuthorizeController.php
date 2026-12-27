<?php

declare(strict_types=1);

namespace OCA\ChamadeTalk\Controller;

use OCA\ChamadeTalk\AppInfo\Application;
use OCA\ChamadeTalk\Service\BotService;
use OCA\ChamadeTalk\Service\E2eeService;
use OCA\ChamadeTalk\Traits\Gateway;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

/**
 * Authorization controller for external partner services.
 *
 * Implements an OAuth-like redirect flow:
 * 1. GET /authorize — show approval page (NC session required)
 * 2. POST /authorize — create bot user, callback to external service, redirect
 *
 * Auth: NC session + CSRF (user-facing, not HMAC).
 */
class AuthorizeController extends Controller {

    use Gateway;

    public function __construct(
        string $appName,
        IRequest $request,
        private IConfig $config,
        private IAppManager $appManager,
        private IGroupManager $groupManager,
        private IUserManager $userManager,
        private IUserSession $userSession,
        private ISecureRandom $random,
        private IClientService $clientService,
        private LoggerInterface $logger,
        private BotService $botService,
        private E2eeService $e2ee,
    ) {
        parent::__construct($appName, $request);
    }

    // ========================================================================
    // show — GET /authorize
    // ========================================================================

    /**
     * Show the authorization approval page.
     *
     * Query params: state, agent_name, callback_url (only checked, see Traits\Gateway)
     *
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function show(): TemplateResponse|JSONResponse {
        if ($this->isForeignLink()) {
            return $this->foreignLink();
        }

        return new TemplateResponse(Application::APP_ID, 'authorize', [
            'state' => $this->request->getParam('state', ''),
            'agent_name' => $this->request->getParam('agent_name', 'AI Agent'),
            'gateway' => (string) parse_url($this->gatewayUrl(), PHP_URL_HOST),
        ]);
    }

    private function foreignLink(): JSONResponse {
        return new JSONResponse(['error' => 'This link was not made by ' . $this->gatewayUrl()], 400);
    }

    // ========================================================================
    // approve — POST /authorize
    // ========================================================================

    /**
     * Process the authorization: create bot user, callback, redirect.
     *
     * @NoAdminRequired
     */
    public function approve(): RedirectResponse|JSONResponse {
        $state = $this->request->getParam('state', '');
        $agentName = $this->request->getParam('agent_name', 'AI Agent');

        if ($this->isForeignLink()) {
            return $this->foreignLink();
        }
        if (empty($state)) {
            return new JSONResponse(['error' => 'state missing'], 400);
        }

        // Get current NC user
        $currentUser = $this->userSession->getUser();
        if ($currentUser === null) {
            return new JSONResponse(['error' => 'Not authenticated'], 401);
        }

        $ownerNcUsername = $currentUser->getUID();
        $result = $this->createBotAndCallback($state, $agentName, $ownerNcUsername);
        if ($result['error'] !== null) {
            return $result['error'];
        }

        return new RedirectResponse($this->gatewayUrl() . '/dashboard?nctalk=connected');
    }

    // ========================================================================
    // Shared helpers
    // ========================================================================

    /**
     * Public entry point for other controllers to run the approval step.
     * ConnectController (NC-first inverse flow) calls this after validating
     * its own state — keeps bot-creation logic in a single place.
     */
    public function processApproval(string $state, string $agentName, string $ownerNcUsername = ''): array {
        return $this->createBotAndCallback($state, $agentName, $ownerNcUsername);
    }

    /**
     * Create bot user, register in appconfig, callback to external service.
     * Returns ['error' => null, 'bot_login' => string] on success,
     * or ['error' => JSONResponse, 'bot_login' => ''] on failure.
     */
    private function createBotAndCallback(string $state, string $agentName, string $ownerNcUsername = ''): array {
        $brandId = str_replace('_talk', '', Application::APP_ID);

        // Self-heal: the default Talk bot is only registered by
        // InstallStep on fresh install, not on App Store update. Users
        // upgrading from pre-2.2.0 never get default_bot_id populated,
        // so AttendeesListener silently skips auto-enable and every
        // bot room is stuck in text-only polling mode. Re-check here.
        $brandName = $this->config->getAppValue(Application::APP_ID, 'brand_name', 'Chamade');
        $this->botService->ensureDefaultBotInstalled($brandName);

        // Create bot user: {brand_id}-bot-{random}
        $suffix = strtolower($this->random->generate(8, ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS));
        $botUsername = $brandId . '-bot-' . $suffix;
        // Generate a password that satisfies the default Nextcloud
        // password_policy app (upper + lower + digits + symbol). The older
        // CHAR_ALPHANUMERIC set was rejected on instances that enforce
        // complexity, causing createUser() to throw and the whole authorize
        // flow to abort with "Failed to create bot user".
        $botPassword =
            $this->random->generate(8, ISecureRandom::CHAR_UPPER) .
            $this->random->generate(8, ISecureRandom::CHAR_LOWER) .
            $this->random->generate(8, ISecureRandom::CHAR_DIGITS) .
            $this->random->generate(8, '!@#$%^&*()-_=+[]{}');

        try {
            $this->userManager->createUser($botUsername, $botPassword);
        } catch (\Exception $e) {
            $this->logger->error("Failed to create bot user {$botUsername}: " . $e->getMessage(), [
                'app' => Application::APP_ID,
            ]);
            return ['error' => new JSONResponse(['error' => 'Failed to create bot user'], 500), 'bot_login' => ''];
        }

        // Set display name: "Brand (owner)" for identification
        $botUser = $this->userManager->get($botUsername);
        if ($botUser !== null) {
            $brandName = $this->config->getAppValue(Application::APP_ID, 'brand_name', 'Chamade');
            $displayName = !empty($ownerNcUsername)
                ? $brandName . ' (' . $ownerNcUsername . ')'
                : $brandName;
            $botUser->setDisplayName($displayName);
        }

        // Track bot username in appconfig for ChatListener filtering
        $botUsers = json_decode(
            $this->config->getAppValue(Application::APP_ID, 'bot_users', '[]'),
            true
        ) ?: [];
        if (!in_array($botUsername, $botUsers)) {
            $botUsers[] = $botUsername;
            $this->config->setAppValue(Application::APP_ID, 'bot_users', json_encode($botUsers));
        }

        // Store bot → owner mapping for room authorization (ChatListener)
        if (!empty($ownerNcUsername)) {
            $botOwners = json_decode(
                $this->config->getAppValue(Application::APP_ID, 'bot_owners', '{}'),
                true
            ) ?: [];
            $botOwners[$botUsername] = $ownerNcUsername;
            $this->config->setAppValue(Application::APP_ID, 'bot_owners', json_encode($botOwners));
        }

        // Persist the bot user password so local code paths that need
        // moderator OCS credentials (ChatListener::lookupRoomType for the
        // owner-DM auto-authorize check, and any future helper) can look
        // it up. Without this entry, ChatListener silently drops every
        // message from the owner because it cannot determine that the
        // DM is a ONE_TO_ONE room.
        $botPasswords = json_decode(
            $this->config->getAppValue(Application::APP_ID, 'bot_passwords', '{}'),
            true
        ) ?: [];
        $botPasswords[$botUsername] = $botPassword;
        $this->config->setAppValue(Application::APP_ID, 'bot_passwords', json_encode($botPasswords));

        // Create visibility group: bot + owner in same group (hides bot from other users)
        if (!empty($ownerNcUsername)) {
            $brandName = $this->config->getAppValue(Application::APP_ID, 'brand_name', 'Chamade');
            $groupId = $brandName . '-' . $ownerNcUsername;
            $group = $this->groupManager->get($groupId);
            if ($group === null) {
                $group = $this->groupManager->createGroup($groupId);
            }
            if ($group !== null) {
                $ownerUser = $this->userManager->get($ownerNcUsername);
                if ($ownerUser !== null && !$group->inGroup($ownerUser)) {
                    $group->addUser($ownerUser);
                }
                if ($botUser !== null && !$group->inGroup($botUser)) {
                    $group->addUser($botUser);
                }
            }
        }

        $this->config->setAppValue(Application::APP_ID, 'callback_url', $this->callbackUrl());
        $this->config->setAppValue(Application::APP_ID, 'backend_url', $this->backendUrl());

        // Get NC URL and API secret
        $ncUrl = rtrim($this->request->getServerProtocol() . '://' . $this->request->getServerHost(), '/');
        $apiSecret = $this->config->getAppValue(Application::APP_ID, 'api_secret', '');
        $appId = Application::APP_ID;

        // Server-to-server callback
        try {
            $client = $this->clientService->newClient();
            $client->post($this->callbackUrl(), [
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
                'body' => json_encode([
                    'state' => $state,
                    'nc_url' => $ncUrl,
                    'bot_login' => $botUsername,
                    'bot_password' => $botPassword,
                    'api_secret' => $apiSecret,
                    'app_id' => $appId,
                    'nc_username' => $ownerNcUsername,
                    // v3.0+ capability advertisement. Chamade persists these
                    // per-connection and uses them to route chat sends
                    // (unified_send → addon endpoint, otherwise OCS).
                    // e2ee_schemes reflects admin state at callback time;
                    // the user reconnects after toggling E2EE to refresh.
                    'capabilities' => ['unified_send'],
                    'e2ee_schemes' => $this->e2ee->isEnabled() ? [E2eeService::SCHEME] : [],
                ]),
                'timeout' => 15,
            ]);
        } catch (\Exception $e) {
            // Callback failed — clean up bot user
            $this->logger->error("Authorize callback failed: " . $e->getMessage(), [
                'app' => Application::APP_ID,
            ]);
            $botUser = $this->userManager->get($botUsername);
            if ($botUser !== null) {
                $botUser->delete();
            }
            return ['error' => new JSONResponse(['error' => 'Callback to external service failed'], 502), 'bot_login' => ''];
        }

        $this->logger->info("Authorization approved: created bot {$botUsername} (owner: {$ownerNcUsername})", [
            'app' => Application::APP_ID,
        ]);

        return ['error' => null, 'bot_login' => $botUsername];
    }
}
