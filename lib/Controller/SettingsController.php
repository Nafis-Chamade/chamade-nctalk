<?php
declare(strict_types=1);

namespace OCA\ChamadeTalk\Controller;

use OCA\ChamadeTalk\AppInfo\Application;
use OCA\ChamadeTalk\Service\AddonConfig;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\{JSONResponse, RedirectResponse};
use OCP\{IConfig, IRequest, IURLGenerator};

class SettingsController extends Controller {
    public function __construct(
        string $appName, IRequest $request, private IConfig $config, private IURLGenerator $urls,
    ) {
        parent::__construct($appName, $request);
    }

    public function save(): JSONResponse|RedirectResponse {
        try {
            $origin = AddonConfig::validateOrigin((string) $this->request->getParam('instance_origin', ''));
        } catch (\InvalidArgumentException) {
            return new JSONResponse(['error' => 'The Chamade address must be an https:// one, without a path'], 400);
        }
        $this->config->setAppValue(Application::APP_ID, 'instance_origin', $origin);
        return new RedirectResponse($this->urls->getAbsoluteURL('/settings/admin/talk'));
    }
}
