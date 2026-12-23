<?php

namespace App\Mail;

use App\Actions\Estimates\EmailEstimate;
use App\Models\Attachment;
use App\Models\Estimate;
use App\Models\EstimateOption;
use App\Models\User;
use App\Support\Pricing\CustomerEstimateRows;
use App\Support\Pricing\PricedEstimate;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment as MailAttachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class CustomerEstimate extends Mailable
{
    /** @param Collection<int, Attachment> $files */
    public function __construct(
        private Estimate $estimate,
        private EstimateOption $option,
        private PricedEstimate $priced,
        private User $sender,
        private string $subjectLine,
        private string $introduction,
        private Collection $files,
        private string $link,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(config('mail.customers.from_address'), EmailEstimate::company($this->estimate)),
            replyTo: [new Address($this->sender->email, $this->sender->name)],
            subject: $this->subjectLine,
        );
    }

    public function content(): Content
    {
        $rows = CustomerEstimateRows::for($this->option, $this->priced);

        return new Content(
            view: 'mail.customer-estimate',
            text: 'mail.customer-estimate-text',
            with: [
                'company' => EmailEstimate::company($this->estimate),
                'introduction' => $this->introduction,
                'number' => $this->estimate->id,
                'client' => $this->estimate->recipientName(),
                'preparedBy' => $this->estimate->created_by_name,
                'sharedFiles' => $this->files,
                'property' => $this->estimate->proposal->property->address ?? $this->estimate->lead->property?->address,
                'heading' => $this->option->name === 'Option 1' ? '' : $this->option->name,
                'description' => $this->option->description,
                'scope' => array_intersect_key($this->estimate->homeowner_presentation ?? [], Estimate::PRESENTATION_SCOPE),
                'rows' => $rows,
                'priced' => $this->priced,
                'added' => array_sum(array_column($rows['added'], 'cents')),
                'link' => $this->link,
            ],
        );
    }

    /** @return list<MailAttachment> */
    public function attachments(): array
    {
        return array_values($this->files->map(fn (Attachment $file): MailAttachment => MailAttachment::fromStorageDisk($file->disk, $file->path)
            ->as(str_replace(["\r", "\n", '/', '\\'], '_', $file->original_name))
            ->withMime($file->mime_type))->all());
    }
}
