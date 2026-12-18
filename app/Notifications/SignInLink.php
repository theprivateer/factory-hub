<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Emails a person a link that signs them in. It isn't queued, so the mail is sent within the request.
 */
class SignInLink extends Notification
{
    public const int EXPIRES_IN_MINUTES = 15;

    public function __construct(public string $url) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(User $notifiable): MailMessage
    {
        $app = config('app.name');

        return (new MailMessage)
            ->subject("Sign in to {$app}")
            ->greeting("Hi {$notifiable->name},")
            ->line("Use the button below to sign in to {$app}.")
            ->action('Sign in', $this->url)
            ->line('The link works once, within '.self::EXPIRES_IN_MINUTES." minutes. If you didn't ask to sign in, you can ignore this email.");
    }
}
