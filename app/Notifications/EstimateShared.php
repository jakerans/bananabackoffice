<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class EstimateShared extends Notification
{
    public function __construct(public int $estimateId, public string $sender) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array{estimate_id: int, message: string} */
    public function toArray(object $notifiable): array
    {
        return [
            'estimate_id' => $this->estimateId,
            'message' => __(':sender shared estimate #:number with you.', ['sender' => $this->sender, 'number' => $this->estimateId]),
        ];
    }
}
