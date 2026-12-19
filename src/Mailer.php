<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

/** Sends plain-text mail as the PLUMA_MAIL_ settings say (ENV-SPEC.md). */
final class Mailer
{
	private function __construct(private readonly Env $env, private readonly string $provider, private readonly string $from, private readonly string $fromName)
	{
	}

	/** @throws RuntimeException naming the missing setting, never a value. */
	public static function from(Env $env): self
	{
		$provider = $env->get('PLUMA_MAIL_PROVIDER');
		if ($provider !== 'smtp' && $provider !== 'server') {
			throw new RuntimeException('PLUMA_MAIL_PROVIDER must be smtp or server');
		}
		if (preg_match('/^(?:(.*?)\s*<([^<>]+)>|([^<>]+))$/D', trim((string) $env->get('PLUMA_MAIL_FROM')), $found) !== 1) {
			throw new RuntimeException('PLUMA_MAIL_FROM must be an address, or Name <address>');
		}
		$address = $found[2] !== '' ? $found[2] : $found[3];
		if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
			throw new RuntimeException('PLUMA_MAIL_FROM must be an address, or Name <address>');
		}
		if ($provider === 'smtp' && $env->get('PLUMA_MAIL_HOST') === null) {
			throw new RuntimeException('PLUMA_MAIL_HOST is not set');
		}
		if (! class_exists(PHPMailer::class)) {
			throw new RuntimeException('PHPMailer is not installed; run composer install');
		}

		return new self($env, $provider, $address, trim($found[1] ?? '', " \t\""));
	}

	/** Returns only when the server or mail function accepted the message (FRM-9). */
	public function send(string $to, string $subject, string $body, ?string $replyTo): void
	{
		$mail = new PHPMailer(true);
		$mail->CharSet = PHPMailer::CHARSET_UTF8;
		if ($this->provider === 'smtp') {
			$mail->isSMTP();
			$mail->Host = (string) $this->env->get('PLUMA_MAIL_HOST');
			$mail->Port = (int) ($this->env->get('PLUMA_MAIL_PORT') ?? 587);
			$mail->Timeout = 10;
			$secure = $this->env->get('PLUMA_MAIL_SECURE') ?? 'tls';
			if (! in_array($secure, ['tls', 'ssl', 'none'], true)) {
				throw new RuntimeException('PLUMA_MAIL_SECURE must be tls, ssl or none');
			}
			$mail->SMTPSecure = $secure === 'none' ? '' : $secure;
			$mail->SMTPAutoTLS = $secure !== 'none';
			if (($user = $this->env->get('PLUMA_MAIL_USER')) !== null) {
				$mail->SMTPAuth = true;
				$mail->Username = $user;
				$mail->Password = (string) $this->env->get('PLUMA_MAIL_PASSWORD');
			}
		} else {
			$mail->isMail();
		}
		$mail->setFrom($this->from, $this->fromName);
		$mail->addAddress($to);
		if ($replyTo !== null) {
			$mail->addReplyTo($replyTo);
		}
		$mail->isHTML(false);
		$mail->Subject = $subject;
		$mail->Body = $body;
		$mail->send();
	}
}
