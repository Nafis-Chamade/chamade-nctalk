<?php

declare(strict_types=1);

namespace OCA\ChamadeTalk\Listener;

use OCA\ChamadeTalk\AppInfo\Application;
use OCA\ChamadeTalk\Service\AddonBots;
use OCA\ChamadeTalk\Service\AddonConfig;
use OCA\ChamadeTalk\Service\BotService;
use OCA\ChamadeTalk\Service\ChatDelivery;
use OCA\Talk\Events\BotInvokeEvent;
use OCA\Talk\Manager;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Room;
use OCA\Talk\Service\ParticipantService;
use OCP\Comments\ICommentsManager;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/** DM ingress. No local commands, polling or synchronous bot replies. */
class ChatListener implements IEventListener {
    public function __construct(
        private AddonConfig $addon,
        private AddonBots $bots,
        private Manager $rooms,
        private ParticipantService $participants,
        private ICommentsManager $comments,
        private ChatDelivery $delivery,
        private LoggerInterface $logger,
    ) {}

    public function handle(Event $event): void {
        if (!$event instanceof BotInvokeEvent || $event->getBotUrl() !== BotService::BOT_URL) {
            return;
        }
        $data = $event->getMessage();
        $object = $data['object'] ?? [];
        $actor = $data['actor'] ?? [];
        // Talk emits Create for a text and Activity for the rest: only its native comment, read below, tells a
        // shared file from a call or an arrival.
        $verb = ['Create' => 'comment', 'Activity' => 'object_shared'][$data['type'] ?? ''] ?? null;
        if ($verb === null || ($object['type'] ?? '') !== 'Note' || ($actor['type'] ?? '') !== 'Person'
            || !str_starts_with($actor['id'] ?? '', 'users/')) {
            return;
        }
        $senderUid = substr($actor['id'], 6);
        $nativeId = $object['id'] ?? null;
        $id = is_string($nativeId) || is_int($nativeId)
            ? filter_var($nativeId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        $token = $data['target']['id'] ?? '';
        $decoded = json_decode($object['content'] ?? '', true);
        $message = $decoded['message'] ?? null;
        if ($id === false || $senderUid === '' || !is_string($token) || $token === ''
            || !is_string($message) || $this->bots->isBot($senderUid)) {
            return;
        }
        $attachments = [];
        foreach (($decoded['parameters'] ?? []) as $key => $parameter) {
            if (!is_array($parameter)) { continue; }
            if (($parameter['type'] ?? '') === 'file') {
                $attachments[] = ['file_id' => (string) ($parameter['id'] ?? ''),
                    'name' => $parameter['name'] ?? '', 'mime' => $parameter['mimetype'] ?? '',
                    'size' => (int) ($parameter['size'] ?? 0)];
                $message = str_replace('{' . $key . '}', '', $message);
            } else {
                $message = str_replace('{' . $key . '}', (string) ($parameter['name'] ?? ''), $message);
            }
        }
        if ($attachments !== []) { $message = trim($message); }
        if ($attachments === [] && trim($message) === '') { return; }

        try {
            $room = $this->rooms->getRoomByToken($token);
            if ($room->getType() !== Room::TYPE_ONE_TO_ONE) {
                return;
            }
            $recipients = [];
            foreach ($this->participants->getParticipantsForRoom($room) as $participant) {
                $attendee = $participant->getAttendee();
                if ($attendee->getActorType() === Attendee::ACTOR_USERS) {
                    $uid = $attendee->getActorId();
                    $secret = $this->bots->secret($uid);
                    if ($secret !== '') {
                        $recipients[$uid] = $secret;
                    }
                }
            }
            if (count($recipients) !== 1) {
                return;
            }
            // InvocationData has no published field. Read Talk's native comment;
            // never substitute delivery time, room last-message ID or a made-up ID.
            $comment = $this->comments->get((string) $id);
            $published = $comment->getCreationDateTime()?->getTimestamp();
            if ($comment->getObjectType() !== 'chat' || $comment->getObjectId() !== (string) $room->getId()
                || $comment->getVerb() !== $verb || $comment->getActorType() !== Attendee::ACTOR_USERS
                || $comment->getActorId() !== $senderUid || $published === null || $published <= 0) {
                return;
            }
            $uid = (string) array_key_first($recipients);
            $payload = json_encode([
                'nc_url' => $this->addon->ncUrl(), 'bot_uid' => $uid,
                'message_id' => $id, 'published' => $published,
                'type' => $data['type'], 'room_token' => $token, 'room_type' => $room->getType(),
                'sender' => $actor['name'] ?? '', 'sender_id' => $actor['id'], 'message' => $message,
            ] + ($attachments !== [] ? ['attachments' => $attachments] : []), JSON_THROW_ON_ERROR);
            $this->delivery->send($uid, $payload);
        } catch (\Exception $e) {
            // HTTP/provider exceptions may contain credentials or message text.
            $this->logger->warning('Talk chat webhook delivery failed', ['app' => Application::APP_ID]);
        }
    }
}
