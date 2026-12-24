<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Channel\Mail;

use GouveaTech\Mailer\Exception\InvalidAddressException;
use GouveaTech\Mailer\Exception\InvalidMessageException;
use GouveaTech\Mailer\Exception\MailerException;
use GouveaTech\Mailer\Exception\TransportException;
use GouveaTech\Mailer\Mailer;
use GouveaTech\Mailer\Message;
use GouveaTech\Mailer\Outcome;
use GouveaTech\Notifications\ChannelDelivery;
use GouveaTech\Notifications\ChannelOutcome;
use GouveaTech\Notifications\Contract\NotificationChannelInterface;

/**
 * The "mail" channel, on gouveatech/mailer. Sends one message to the recipient's email route with the rendered
 * subject, plain text and optional HTML, plus X-GT-Notification-Id and X-GT-Delivery-Id headers (the delivery id
 * lets receiving systems deduplicate a message delivered twice).
 *
 * Results follow the mailer's own classification: accepted by the SMTP server (not proof of delivery or of
 * reading); a temporary failure where the message was certainly not sent is retryable; an uncertain outcome (the
 * whole message was written and the reply never came) is UNCERTAIN and never retried automatically, because the
 * server may have accepted it; invalid addresses, refused recipients and other permanent errors are not retried.
 */
final class MailChannel implements NotificationChannelInterface
{
    public const NAME = 'mail';

    public function __construct(
        private readonly Mailer $mailer,
        private readonly string $fromEmail,
        private readonly string $fromName = '',
        private readonly ?string $replyTo = null,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function send(ChannelDelivery $delivery): ChannelOutcome
    {
        try {
            $message = Message::create()
                ->from($this->fromEmail, $this->fromName)
                ->to($delivery->route, $delivery->recipient->name)
                ->subject($delivery->message->subject)
                ->text($delivery->message->text)
                ->header('X-GT-Notification-Id', $delivery->notification->id)
                ->header('X-GT-Delivery-Id', $delivery->deliveryId);
            if ($delivery->message->html !== null) {
                $message = $message->html($delivery->message->html);
            }
            if ($this->replyTo !== null) {
                $message = $message->replyTo($this->replyTo);
            }
            $result = $this->mailer->send($message);
        } catch (InvalidAddressException) {
            return ChannelOutcome::failed('invalid_address', false);
        } catch (InvalidMessageException) {
            return ChannelOutcome::failed('invalid_message', false);
        } catch (TransportException $e) {
            if ($e->outcome() === Outcome::Uncertain) {
                return ChannelOutcome::uncertain('smtp_uncertain');
            }

            return $e->isRetryable() ? ChannelOutcome::failed('smtp_temporary', true) : ChannelOutcome::failed('smtp_rejected', false);
        } catch (MailerException) {
            return ChannelOutcome::failed('mail_configuration', false);
        }
        if ($result->accepted() === []) {
            return ChannelOutcome::failed('smtp_rejected', false);
        }
        $reference = $result->messageId();

        return ChannelOutcome::accepted('smtp_accepted', preg_match('/\A[\x21-\x7E]{1,255}\z/D', $reference) === 1 ? $reference : null);
    }
}
