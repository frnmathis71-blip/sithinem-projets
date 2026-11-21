<?php

namespace App\Mail\Transport;

use App\Contracts\EmailSender;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;

/**
 * Laravel mailer (MAIL_MAILER=brevo) that hands every Mailable and Notification to the e-mail provider's API.
 * The provider's verified sender is used whatever "From" the message carries.
 */
class ApiMailTransport extends AbstractTransport
{
    public function __construct(private readonly EmailSender $sender)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        if (! $original instanceof Message) {
            throw new \LogicException('Raw messages are not supported by the API mailer.');
        }
        $email = MessageConverter::toEmail($original);
        if ($email->getAttachments() !== []) {
            throw new \LogicException('Attachments are not supported by the API mailer.');
        }
        $map = fn (array $addresses): array => array_values(array_map(fn (Address $address) => ['email' => $address->getAddress(), 'name' => $address->getName() ?: null], $addresses));
        $replyTo = $map($email->getReplyTo())[0] ?? null;
        $html = $email->getHtmlBody();
        $text = $email->getTextBody();
        $this->sender->sendHtml(
            $map($email->getTo()),
            (string) $email->getSubject(),
            is_string($html) ? $html : null,
            is_string($text) ? $text : null,
            $map($email->getCc()),
            $map($email->getBcc()),
            $replyTo,
        );
    }

    public function __toString(): string
    {
        return 'api';
    }
}
