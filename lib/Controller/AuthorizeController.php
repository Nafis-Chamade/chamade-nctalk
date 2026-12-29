<?php
declare(strict_types=1);

namespace OCA\ChamadeTalk\Controller;

use OCA\ChamadeTalk\AppInfo\Application;
use OCA\ChamadeTalk\Service\{AddonBots, AddonConfig, BotService};
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\{ContentSecurityPolicy, JSONResponse, RedirectResponse, TemplateResponse};
use OCP\Http\Client\IClientService;
use OCP\{IAvatarManager, IGroupManager, IRequest, IUserManager, IUserSession};

class AuthorizeController extends Controller {
    public function __construct(
        string $appName, IRequest $request, private IUserSession $session,
        private IGroupManager $groups, private IUserManager $users,
        private IClientService $http, private AddonConfig $addon,
        private AddonBots $bots, private BotService $talk, private IAvatarManager $avatars,
    ) {
        parent::__construct($appName, $request);
    }

    private function guard(): ?JSONResponse {
        if ((int) \OCP\Util::getVersion()[0] < 31) {
            return new JSONResponse(['error' => 'Nextcloud 31 or later is required, with Talk 21 or later'], 400);
        }
        $user = $this->session->getUser();
        if (!$user || !$this->groups->isAdmin($user->getUID())) {
            return new JSONResponse(['error' => 'Sign in to Nextcloud as an administrator'], 403);
        }
        return null;
    }

    /**
     * @NoCSRFRequired
     */
    public function show(): TemplateResponse|JSONResponse {
        if ($error = $this->guard()) {
            return $error;
        }
        $page = new TemplateResponse(Application::APP_ID, 'authorize', [
            'state' => (string) $this->request->getParam('state', ''),
            'instance_origin' => $this->addon->origin(),
        ], TemplateResponse::RENDER_AS_GUEST);
        // Approving ends on Chamade, and browsers apply form-action to that redirect too.
        $policy = new ContentSecurityPolicy();
        $policy->addAllowedFormActionDomain($this->addon->origin());
        $page->setContentSecurityPolicy($policy);
        return $page;
    }

    public function approve(): RedirectResponse|JSONResponse|TemplateResponse {
        if ($error = $this->guard()) {
            return $error;
        }
        if (!$this->request->passesCSRFCheck()) {
            return new JSONResponse(['error' => 'This page is too old: start again from Chamade'], 403);
        }
        $origin = $this->addon->origin();
        $state = (string) $this->request->getParam('state', '');
        if ($state === '' || strlen($state) > 4096) {
            return new JSONResponse(['error' => 'Incomplete address: start again from Chamade'], 400);
        }
        if (!$this->bots->claim('consumed_state', $state)) {
            return new RedirectResponse($origin . '/connect/return');
        }
        if (!$this->talk->ensureDefaultBotInstalled('Chamade')) {
            return new JSONResponse(['error' => 'Talk did not register the bot'], 503);
        }
        $login = str_replace('_talk', '', Application::APP_ID) . '-bot-' . bin2hex(random_bytes(12));
        $password = 'Aa1!' . bin2hex(random_bytes(32));
        $secret = bin2hex(random_bytes(32));
        try {
            $user = $this->users->createUser($login, $password);
            if (!$user) {
                return new JSONResponse(['error' => 'Nextcloud did not create the bot user'], 500);
            }
            $user->setDisplayName('Chamade');
            $this->bots->register($user->getUID(), $secret);
        } catch (\Throwable) {
            return new JSONResponse(['error' => 'Nextcloud did not create the bot user'], 500);
        }
        try {
            $this->avatars->getAvatar($user->getUID())->set(file_get_contents(dirname(__DIR__, 2) . '/img/app.png'));
        } catch (\Throwable) {
            // Without its picture, the bot shows the first letter of its name.
        }
        try {
            $response = $this->http->newClient()->post($origin . '/api/bindings/complete', [
                'headers' => ['Content-Type' => 'application/json'],
                'body' => json_encode(['state' => $state, 'nc_url' => $this->addon->ncUrl(),
                    'bot_login' => $login, 'bot_password' => $password, 'bot_secret' => $secret]),
                'timeout' => 15, 'allow_redirects' => false, 'http_errors' => false,
            ]);
            if ($response->getStatusCode() >= 400 && $response->getStatusCode() < 500) {
                if (!$this->bots->remove($user->getUID(), false)) {
                    return new JSONResponse(['error' => 'Chamade refused the bot, and Nextcloud did not delete its user'], 503);
                }
            }
        } catch (\Throwable) {
            // Unknown outcome: retain credentials; Chamade owns reconciliation.
            return new TemplateResponse(Application::APP_ID, 'unanswered', ['instance_origin' => $origin],
                TemplateResponse::RENDER_AS_GUEST);
        }
        return new RedirectResponse($origin . '/connect/return');
    }
}
