<?php
declare(strict_types=1);

namespace OCA\ChamadeTalk\Settings;

use OCA\ChamadeTalk\AppInfo\Application;
use OCA\ChamadeTalk\Service\AddonConfig;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;

class AdminSettings implements ISettings {
    public function __construct(private AddonConfig $addon) {}

    public function getForm(): TemplateResponse {
        return new TemplateResponse(Application::APP_ID, 'settings', [
            'instance_origin' => $this->addon->origin(),
            'start_url' => $this->addon->startUrl(),
        ]);
    }

    public function getSection(): string { return 'talk'; }
    public function getPriority(): int { return 90; }
}
