<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A new alert, sent to the browser of its user through Reverb (docs/mqtt/mqtt-contract.md, section 5).
 * ShouldBroadcastNow: sent at once by the process that dispatches it (alerts:listen), without a queue.
 */
class AlertCreated implements ShouldBroadcastNow
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $alert  the Alert of docs/api/eapi-web.yaml (same shape as GET /alerts)
     */
    public function __construct(
        public readonly string $userId,
        public readonly array $alert,
    ) {}

    /**
     * Private channel "private-users.{userId}": only its user can subscribe (routes/channels.php).
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('users.'.$this->userId)];
    }

    /**
     * Event name in the browser (Echo listens to ".alert.created"). Without it, it would be the class name.
     */
    public function broadcastAs(): string
    {
        return 'alert.created';
    }

    /**
     * Only the alert goes to the browser: without it, Laravel would send every public property (the userId too).
     */
    public function broadcastWith(): array
    {
        return $this->alert;
    }
}
