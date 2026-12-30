<?php

namespace App\Console\Commands;

use App\Support\Twilio\TwilioConnection;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('backoffice:twilio-check')]
#[Description('Verify the six local Twilio lines and their existing Monumental routes without changing them')]
class CheckTwilio extends Command
{
    public function handle(TwilioConnection $connection): int
    {
        $result = $connection->check();
        $this->line($result['message']);

        foreach ($result['lines'] as $label => $status) {
            $this->line($label.' — '.$status);
        }

        return $result['verified'] ? self::SUCCESS : self::FAILURE;
    }
}
