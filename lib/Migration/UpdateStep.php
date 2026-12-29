<?php

declare(strict_types=1);

namespace OCA\ChamadeTalk\Migration;

use OCA\ChamadeTalk\AppInfo\Application;
use OCA\ChamadeTalk\Service\AddonBots;
use OCA\ChamadeTalk\Service\BotService;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

class UpdateStep implements IRepairStep {
    public function __construct(
        private IConfig $config,
        private IUserManager $users,
        private AddonBots $bots,
        private BotService $botService,
    ) {}

    public function getName(): string {
        return 'Update ' . Application::APP_ID . ' to 4.0';
    }

    public function run(IOutput $output): void {
        $keys = $this->config->getAppKeys(Application::APP_ID);
        if (!in_array('api_secret', $keys, true)) {
            return;
        }
        $prefix = str_replace('_talk', '', Application::APP_ID) . '-bot-';
        $botUsers = json_decode($this->config->getAppValue(Application::APP_ID, 'bot_users', '[]'), true) ?: [];
        foreach ($botUsers as $uid) {
            if (is_string($uid) && str_starts_with($uid, $prefix) && !$this->bots->isBot($uid)) {
                $user = $this->users->get($uid);
                try {
                    $kept = $user !== null && !$user->delete();
                } catch (\Throwable) {
                    $kept = true;
                }
                if ($kept) {  // One account that stays never keeps the old secrets in service.
                    $output->warning('Delete the account ' . $uid . ' by hand');
                }
            }
        }
        if (!class_exists(\OCA\Talk\Events\BotUninstallEvent::class)
            || !class_exists(\OCA\Talk\Events\BotInstallEvent::class)) {
            throw new \RuntimeException('Enable Talk, then disable and enable this app to complete the update');
        }
        $this->botService->uninstallBot();
        $this->config->deleteAppValue(Application::APP_ID, 'default_bot_id');
        $secret = bin2hex(random_bytes(32));
        // Persist before dispatch so an interrupted install can be removed on retry.
        $this->config->setAppValue(Application::APP_ID, 'default_bot_secret', $secret);
        $this->botService->installBot($this->config->getAppValue(Application::APP_ID, 'brand_name', 'Chamade'), $secret);

        foreach (array_merge([
            'api_secret_since', 'callback_url', 'backend_url', 'gateway_url', 'partner_url',
            'api_key', 'user_links', 'bot_users', 'bot_passwords', 'bot_owners', 'authorized_rooms',
            'pair_code', 'pair_code_expires', 'pending_nc_state',
        ], array_filter($keys, fn(string $key): bool => str_starts_with($key, 'e2ee_'))) as $key) {
            $this->config->deleteAppValue(Application::APP_ID, $key);
        }
        // Completion marker: every preceding operation can be repeated.
        $this->config->deleteAppValue(Application::APP_ID, 'api_secret');
        $output->info('Updated bot accounts and secrets; each person must reconnect');
    }
}
