<?php

declare(strict_types=1);

namespace OCA\ChamadeTalk\Listener;

use OCA\ChamadeTalk\AppInfo\Application;
use OCA\ChamadeTalk\Service\AddonBots;
use OCA\ChamadeTalk\Service\BotService;
use OCA\Talk\Events\AttendeesAddedEvent;
use OCA\Talk\Events\BotEnabledEvent;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\Bot;
use OCA\Talk\Model\BotConversation;
use OCA\Talk\Model\BotConversationMapper;
use OCA\Talk\Model\BotServerMapper;
use OCA\Talk\Room;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Enables chat events when a bot joins a direct conversation.
 *
 * The auto-enable is critical: spreed only dispatches `BotInvokeEvent`
 * to a bot that is enabled in the conversation, and the Talk bot
 * (registered globally by InstallStep) is never enabled automatically.
 * Without it the chat relay is silently dead in the bot's own DM.
 *
 * The enable is done in-process, exactly like `occ talk:bot:setup` and
 * spreed's own BotController: a `BotConversation` row plus the
 * `BotEnabledEvent`.
 *
 * @template-implements IEventListener<Event>
 */
class AttendeesListener implements IEventListener {

    public function __construct(
        private AddonBots $bots,
        private BotService $botService,
        private BotServerMapper $botServerMapper,
        private BotConversationMapper $botConversationMapper,
        private IEventDispatcher $dispatcher,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Event $event): void {
        if ($event instanceof AttendeesAddedEvent) {
            $this->autoEnableBotForNewAttendees($event->getRoom(), $event->getAttendees());
        }
    }

    /**
     * When one of our bot users is added to a room, make sure the
     * Chamade Talk bot is enabled in that room so `BotInvokeEvent` can
     * fire on subsequent messages. Idempotent.
     *
     * @param Attendee[] $attendees
     */
    private function autoEnableBotForNewAttendees(Room $room, array $attendees): void {
        if ($room->getType() !== Room::TYPE_ONE_TO_ONE) {
            return;
        }
        $botUserAdded = false;
        foreach ($attendees as $attendee) {
            if ($attendee->getActorType() === Attendee::ACTOR_USERS
                && $this->bots->isBot($attendee->getActorId())) {
                $botUserAdded = true;
                break;
            }
        }
        if (!$botUserAdded) {
            return;
        }

        $botId = $this->botService->getDefaultBotId();
        if ($botId <= 0) {
            $this->logger->warning('autoEnableBot: Talk bot is not registered, cannot enable it in room ' . $room->getToken(), [
                'app' => Application::APP_ID,
            ]);
            return;
        }
        $this->enableBotInRoom($room, $botId);
    }

    private function enableBotInRoom(Room $room, int $botId): void {
        $token = $room->getToken();
        if ($room->getType() === Room::TYPE_ONE_TO_ONE_FORMER
            || (method_exists($room, 'isFederatedConversation') && $room->isFederatedConversation())) {
            return;
        }

        try {
            $botServer = $this->botServerMapper->findById($botId);
        } catch (DoesNotExistException) {
            $this->logger->warning("autoEnableBot: Talk bot {$botId} no longer exists", [
                'app' => Application::APP_ID,
            ]);
            return;
        }
        if ($botServer->getState() !== Bot::STATE_ENABLED) {
            $this->logger->warning("autoEnableBot: Talk bot {$botId} is disabled instance-wide, not enabling it in room {$token}", [
                'app' => Application::APP_ID,
            ]);
            return;
        }

        foreach ($this->botConversationMapper->findForToken($token) as $installed) {
            if ($installed->getBotId() === $botId) {
                return;
            }
        }

        $conversationBot = new BotConversation();
        $conversationBot->setBotId($botId);
        $conversationBot->setToken($token);
        $conversationBot->setState(Bot::STATE_ENABLED);
        try {
            $this->botConversationMapper->insert($conversationBot);
        } catch (DbException $e) {
            if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return;
            }
            throw $e;
        }
        $this->dispatcher->dispatchTyped(new BotEnabledEvent($room, $botServer));

        $this->logger->info("Auto-enabled Talk bot {$botId} in room {$token}", [
            'app' => Application::APP_ID,
        ]);
    }
}
