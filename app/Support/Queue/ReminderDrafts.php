<?php

namespace App\Support\Queue;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Review examples only. No recipient, delivery channel, scheduler or send action. */
final class ReminderDrafts
{
    /** @var array<string, array{label: string, timing: string, hours: int, message: string}> */
    public const array EVENTS = [
        'lead' => ['label' => 'Lead follow-up', 'timing' => 'after a new inquiry', 'hours' => 1, 'message' => 'Hi {first_name}, thanks for reaching out to Banana Painting. When would be a good time to discuss your project?'],
        'booked' => ['label' => 'Appointment confirmation', 'timing' => 'after booking', 'hours' => 0, 'message' => 'Hi {first_name}, your estimate visit is booked. Please let us know if your plans change.'],
        'visit' => ['label' => 'Appointment reminder', 'timing' => 'before the visit', 'hours' => 24, 'message' => 'Hi {first_name}, we look forward to meeting you for your estimate.'],
        'estimate' => ['label' => 'Estimate follow-up', 'timing' => 'after estimate delivery', 'hours' => 48, 'message' => 'Hi {first_name}, do you have any questions about your painting estimate?'],
        'signature' => ['label' => 'Unsigned agreement', 'timing' => 'after sending an unsigned agreement', 'hours' => 72, 'message' => 'Hi {first_name}, please review your painting agreement and let us know if anything needs clarification.'],
        'deposit' => ['label' => 'Deposit reminder', 'timing' => 'after issuing a deposit invoice', 'hours' => 48, 'message' => 'Hi {first_name}, please review the deposit invoice for your project. Contact us with any questions.'],
        'scheduled' => ['label' => 'Production scheduling', 'timing' => 'after confirming job dates', 'hours' => 0, 'message' => 'Hi {first_name}, your painting dates are confirmed. Let us know if your access instructions change.'],
        'start' => ['label' => 'Upcoming job', 'timing' => 'before the confirmed start', 'hours' => 24, 'message' => 'Hi {first_name}, our crew is preparing for your project. Please let us know about any last-minute access needs.'],
        'completed' => ['label' => 'Project completion', 'timing' => 'after customer signoff', 'hours' => 0, 'message' => 'Thank you for choosing Banana Painting, {first_name}. Please reach out if you have questions about caring for your new finish.'],
        'review' => ['label' => 'Review request', 'timing' => 'after customer signoff', 'hours' => 48, 'message' => 'Hi {first_name}, would you share your experience with Banana Painting? We appreciate your feedback.'],
        'invoice' => ['label' => 'Outstanding invoice', 'timing' => 'after the invoice due date', 'hours' => 24, 'message' => 'Hi {first_name}, please review your outstanding invoice. If you have already paid, please contact us so we can check our records.'],
    ];

    /** @return array{hours: int, message: string} */
    public static function validate(string $event, string $hours, string $message): array
    {
        $message = trim($message);

        Validator::make([
            'reminderEvent' => $event,
            'reminderHours' => $hours,
            'reminderMessage' => $message,
        ], [
            'reminderEvent' => ['required', Rule::in(array_keys(self::EVENTS))],
            'reminderHours' => ['required', 'integer', 'between:0,720'],
            'reminderMessage' => ['required', 'string', 'max:1000', 'regex:/\A(?:[^{}]++|\{first_name\})++\z/u'],
        ], [
            'reminderMessage.regex' => __('Use only {first_name} as a placeholder.'),
        ])->validate();

        return ['hours' => (int) $hours, 'message' => $message];
    }
}
