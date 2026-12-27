<?php

declare(strict_types=1);

namespace OCA\ChamadeTalk\Migration;

use OCA\ChamadeTalk\AppInfo\Application;
use OCA\ChamadeTalk\Traits\Gateway;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Runs when the addon is updated.
 *
 * Before 3.0.4 a link could choose the two addresses of the gateway, and the one that receives this instance's
 * API secret with them. The addresses are put back to ours. The secret is replaced once, with the bots that were
 * created under it, as when the addon is disabled then enabled: each person connects again.
 */
class UpdateStep implements IRepairStep {

    use Gateway;

    public function __construct(
        private IConfig $config,
        private IAppManager $appManager,
        private InstallStep $install,
        private UninstallStep $uninstall,
    ) {
    }

    public function getName(): string {
        return 'Update ' . Application::APP_ID;
    }

    public function run(IOutput $output): void {
        foreach (['callback_url' => $this->callbackUrl(), 'backend_url' => $this->backendUrl()] as $key => $ours) {
            $stored = $this->config->getAppValue(Application::APP_ID, $key, '');
            if ($stored !== '' && $stored !== $ours) {
                $this->config->setAppValue(Application::APP_ID, $key, $ours);
                $output->warning("{$key} was {$stored}: put back to {$ours}");
            }
        }
        if ($this->config->getAppValue(Application::APP_ID, 'api_secret_since', '') === '') {
            try {
                $this->uninstall->run($output);  // Signs its goodbye with the old secret.
            } catch (\Throwable $e) {
                $output->warning('The old bots were not all removed: ' . $e->getMessage());
            }
            // Whatever happened above, the old secret stops here: this step is never run again.
            $this->config->deleteAppValue(Application::APP_ID, 'api_secret');
            $this->install->run($output);
        }
    }
}
