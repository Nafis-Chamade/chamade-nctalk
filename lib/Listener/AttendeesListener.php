<?php

declare(strict_types=1);

namespace OCA\ChamadeTalk\Listener;

use OCA\ChamadeTalk\AppInfo\Application;
use OCA\ChamadeTalk\Service\BackendWebhookClient;
use OCA\ChamadeTalk\Service\BotService;
use OCA\Talk\Events\AttendeesAddedEvent;
use OCA\Talk\Events\AttendeesRemovedEvent;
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
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Forwards attendee-added and attendee-removed events to the Chamade
 * backend when a bot user is the affected attendee (so Chamade can
 * keep its room→bot mapping fresh without polling), AND auto-enables
 * the addon's Talk bot in any newly-joined room.
 *
 * The auto-enable is critical: spreed only dispatches `BotInvokeEvent`
 * to a bot that is enabled in the conversation, and the Talk bot
 * (registered globally by InstallStep) is never enabled automatically.
 * Without it the chat relay is silently dead — in the bot's own DM as
 * well as in a group room where the owner then types `/activate`.
 *
 * The enable is done in-process, exactly like `occ talk:bot:setup` and
 * spreed's own BotController: a `BotConversation` row plus the
 * `BotEnabledEvent`. Spreed's OCS endpoint is not usable here because it
 * requires a moderator, and the bot user is only a regular participant
 * of a group room created by a human.
 *
 * @template-implements IEventListener<Event>
 */
class AttendeesListener implements IEventListener {

    public function __construct(
        private IConfig $config,
        private BackendWebhookClient $webhook,
        private BotService $botService,
        private BotServerMapper $botServerMapper,
        private BotConversationMapper $botConversationMapper,
        private IEventDispatcher $dispatcher,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Event $event): void {
        if ($event instanceof AttendeesAddedEvent) {
            $this->dispatch($event->getRoom(), $event->getAttendees(), 'attendee_added', '/api/nctalk/attendee-added');
            $this->autoEnableBotForNewAttendees($event->getRoom(), $event->getAttendees());
            return;
        }
        if ($event instanceof AttendeesRemovedEvent) {
            $this->dispatch($event->getRoom(), $event->getAttendees(), 'attendee_removed', '/api/nctalk/attendee-removed');
            return;
        }
    }

    /**
     * @param Attendee[] $attendees
     */
    private function dispatch(Room $room, array $attendees, string $type, string $path): void {
        $botUsers = json_decode(
            $this->config->getAppValue(Application::APP_ID, 'bot_users', '[]'),
            true
        ) ?: [];

        if (empty($botUsers)) {
            return;
        }

        foreach ($attendees as $attendee) {
            if ($attendee->getActorType() !== Attendee::ACTOR_USERS) {
                continue;
            }
            $actorId = $attendee->getActorId();
            if (!in_array($actorId, $botUsers, true)) {
                continue;
            }

            $this->webhook->post($path, [
                'type' => $type,
                'room_token' => $room->getToken(),
                'room_type' => $room->getType(),
                'room_name' => $room->getName(),
                'bot_user_id' => $actorId,
            ]);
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
        $botUsers = json_decode(
            $this->config->getAppValue(Application::APP_ID, 'bot_users', '[]'),
            true
        ) ?: [];
        if (empty($botUsers)) {
            return;
        }

        $botUserAdded = false;
        foreach ($attendees as $attendee) {
            if ($attendee->getActorType() === Attendee::ACTOR_USERS
                && in_array($attendee->getActorId(), $botUsers, true)) {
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
