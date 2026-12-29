<?php

declare(strict_types=1);

namespace OCA\ChamadeTalk\Migration;

use OCA\ChamadeTalk\AppInfo\Application;
use OCA\ChamadeTalk\Service\AddonBots;
use OCA\ChamadeTalk\Service\BotService;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

/** Removes bot accounts and the Talk bot on app:disable and app:remove. */
class UninstallStep implements IRepairStep {
    public function __construct(
        private IConfig $config,
        private IGroupManager $groupManager,
        private AddonBots $bots,
        private BotService $botService,
        private LoggerInterface $logger,
    ) {}

    public function getName(): string {
        return 'Uninstall ' . Application::APP_ID;
    }

    public function run(IOutput $output): void {
        $this->bots->clearRetries();
        $this->logger->info('Running uninstall for ' . Application::APP_ID);
        $this->deleteBotUsers($output);
        $this->uninstallBot($output);
        $this->logger->info('Uninstall completed for ' . Application::APP_ID);
    }

    private function deleteBotUsers(IOutput $output): void {
        $groupId = str_replace('_talk', '', Application::APP_ID) . '-bots';
        $group = $this->groupManager->get($groupId);
        $deleted = $kept = 0;
        if ($group !== null) {
            foreach ($group->getUsers() as $user) {
                $uid = $user->getUID();
                if ($this->bots->isBot($uid)) {
                    $this->bots->remove($uid, false) ? $deleted++ : $kept++;
                }
            }
            $group->delete();
        }
        // Without its bots, nothing of what the add-on kept about them is of use to anybody.
        foreach ($this->config->getAppKeys(Application::APP_ID) as $key) {
            if (preg_match('/^(retired_secret|bot_rooms|nonce|consumed_state' . ($kept ? '' : '|bot_secret') . ')_/', $key)) {
                $this->config->deleteAppValue(Application::APP_ID, $key);
            }
        }
        $output->info("Deleted {$deleted} bot user(s)");
    }

    private function uninstallBot(IOutput $output): void {
        if (!class_exists(\OCA\Talk\Events\BotUninstallEvent::class)) {
            return;
        }
        $this->botService->uninstallBot();
        $this->config->deleteAppValue(Application::APP_ID, 'default_bot_secret');
        $this->config->deleteAppValue(Application::APP_ID, 'default_bot_id');
        $output->info('Talk bot uninstalled');
    }
}
