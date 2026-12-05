<?php

namespace App\Mail;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class StaffInviteMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Tenant $tenant,
        public User $invitee,
        public string $inviteUrl,
        public int $expiresHours = 48,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "You're invited to join {$this->tenant->name} on Restora",
        );
    }

    public function content(): Content
    {
        return new Content(
            htmlString: $this->htmlBody(),
        );
    }

    protected function htmlBody(): string
    {
        $name = e($this->invitee->fullName());
        $restaurant = e($this->tenant->name);
        $url = e($this->inviteUrl);
        $hours = $this->expiresHours;
        $logo = $this->tenant->logoUrl();
        $logoHtml = $logo
            ? '<p><img src="'.e($logo).'" alt="'.e($restaurant).'" height="48" /></p>'
            : '';

        return <<<HTML
<!DOCTYPE html>
<html>
<body style="font-family: system-ui, sans-serif; color: #1a1a1a; line-height: 1.5;">
  {$logoHtml}
  <h1 style="font-size: 1.25rem;">Join {$restaurant}</h1>
  <p>Hi {$name},</p>
  <p>You've been invited to join <strong>{$restaurant}</strong> on Restora. Set your password to activate your account.</p>
  <p><a href="{$url}" style="display:inline-block;padding:0.75rem 1.25rem;background:#111;color:#fff;text-decoration:none;border-radius:8px;">Accept invite</a></p>
  <p style="color:#666;font-size:0.9rem;">This link expires in {$hours} hours.</p>
  <p style="color:#666;font-size:0.85rem;word-break:break-all;">{$url}</p>
</body>
</html>
HTML;
    }
}
