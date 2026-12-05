<?php

namespace App\Mail;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ResetPasswordMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $resetUrl,
        public ?Tenant $tenant = null,
    ) {}

    public function envelope(): Envelope
    {
        $brand = $this->tenant?->name ?? 'Restora';

        return new Envelope(
            subject: "Reset your {$brand} password",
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
        $name = e($this->user->fullName());
        $brand = e($this->tenant?->name ?? 'Restora');
        $url = e($this->resetUrl);
        $logo = $this->tenant?->logoUrl();
        $logoHtml = $logo
            ? '<p><img src="'.e($logo).'" alt="'.e($brand).'" height="48" /></p>'
            : '';

        return <<<HTML
<!DOCTYPE html>
<html>
<body style="font-family: system-ui, sans-serif; color: #1a1a1a; line-height: 1.5;">
  {$logoHtml}
  <h1 style="font-size: 1.25rem;">Reset your password</h1>
  <p>Hi {$name},</p>
  <p>We received a request to reset your password for <strong>{$brand}</strong>.</p>
  <p><a href="{$url}" style="display:inline-block;padding:0.75rem 1.25rem;background:#111;color:#fff;text-decoration:none;border-radius:8px;">Reset password</a></p>
  <p style="color:#666;font-size:0.9rem;">This link expires in 60 minutes. If you did not request a reset, you can ignore this email.</p>
  <p style="color:#666;font-size:0.85rem;word-break:break-all;">{$url}</p>
</body>
</html>
HTML;
    }
}
