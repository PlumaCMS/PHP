<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

use Closure;
use PlumaCMS\Engine\Html as H;
use Throwable;

/** The pluma-form component (COMPONENT-SPEC.md): rendering, and handling a submission. */
final class Forms
{
	public const ELEMENT = '~<pluma-form name="([a-z][a-z0-9-]*)"></pluma-form>~';
	public const TURNSTILE = 'https://challenges.cloudflare.com';
	private const TRAP = 'website_url';
	private const MAX_REQUEST = 65536;

	/** @var array<string, array{values: array<string, string>, errors: array<string, string>, status: string}> */
	private array $state = [];

	/**
	 * @param Closure(string, string, string, ?string): void|null $send   For tests; otherwise PLUMA_MAIL_ settings.
	 * @param Closure(string, string, string): ?bool|null          $verify Turnstile: secret, response, address. Null when unreachable.
	 */
	public function __construct(
		private readonly Site $site,
		private readonly Env $env,
		private readonly Session $session,
		private ?Closure $send = null,
		private readonly ?Closure $verify = null,
		private readonly ?string $rateDir = null,
	) {
	}

	/** @return array<string, mixed>|null */
	private function instance(string $name): ?array
	{
		$found = $this->site->get('components', [])['form'][$name] ?? null;

		return is_array($found) && is_array($found['fields'] ?? null) && is_string($found['recipient'] ?? null) ? $found : null;
	}

	/** Why this form cannot work here, or null. CMP-7. */
	private function unavailable(array $form): ?string
	{
		try {
			if ($this->send === null) {
				Mailer::from($this->env);
			}
		} catch (Throwable $error) {
			return $error->getMessage();
		}

		return isset($form['turnstileSiteKey']) && $this->env->get('PLUMA_TURNSTILE_SECRET') === null ? 'PLUMA_TURNSTILE_SECRET is not set' : null;
	}

	public function render(string $name, string $path): string
	{
		$form = $this->instance($name);
		if ($form === null) {
			return '';
		}
		$id = "form-{$name}";
		if (($why = $this->unavailable($form)) !== null) {
			error_log("Pluma CMS: form {$name} is unavailable: {$why}");

			return '<p class="form-status error" id="' . $id . '">This form is not available right now.</p>';
		}
		$sent = $this->session->get('pluma_sent') ?? [];
		if (isset($sent[$name])) {
			unset($sent[$name]);
			$this->session->set('pluma_sent', $sent ?: null);

			return '<p class="form-status" id="' . $id . '" role="status">' . H::e($form['success'] ?? 'Thank you. Your message has been sent.') . '</p>';
		}
		$state = $this->state[$name] ?? ['values' => [], 'errors' => [], 'status' => ''];
		$token = bin2hex(random_bytes(32));
		$tokens = $this->session->get('pluma_tokens') ?? [];
		$tokens[$token] = time();
		$this->session->set('pluma_tokens', array_slice($tokens, -20, preserve_keys: true));

		$html = '<form class="' . H::e(trim('form ' . ($form['class'] ?? ''))) . '" id="' . $id . '" method="post" action="' . H::url($this->site->href($path)) . '#' . $id . '">'
			. ($state['status'] === '' ? '' : '<p class="field form-status error" role="alert">' . H::e($state['status']) . '</p>')
			. '<input type="hidden" name="pluma_form" value="' . H::e($name) . '"><input type="hidden" name="pluma_token" value="' . $token . '">'
			. '<input type="text" name="' . self::TRAP . '" tabindex="-1" autocomplete="off" aria-hidden="true" hidden>';
		foreach ($form['fields'] as $field) {
			$html .= $this->field($form, $field, "{$id}-{$field['name']}", $state['values'][$field['name']] ?? '', $state['errors'][$field['name']] ?? null);
		}
		if (isset($form['turnstileSiteKey'])) {
			$html .= '<div class="field cf-turnstile" data-sitekey="' . H::e($form['turnstileSiteKey']) . '"></div>';
		}

		return $html . '<div class="field actions"><button type="submit" class="' . H::e(trim('button ' . ($form['buttonClass'] ?? ''))) . '">'
			. H::e($form['submit'] ?? 'Send message') . '</button></div></form>';
	}

	private function field(array $form, array $field, string $id, string $value, ?string $error): string
	{
		$type = $field['type'];
		$required = $field['required'] ?? false;
		$attributes = ' id="' . H::e($id) . '" name="' . H::e($field['name']) . '"' . ($required ? ' required' : '')
			. ($error === null ? '' : ' aria-invalid="true" aria-describedby="' . H::e($id) . '-error"');
		if ($type !== 'checkbox' && ($class = $form['inputClass'] ?? '') !== '') {
			$attributes .= ' class="' . H::e($class) . '"';
		}
		$text = ' maxlength="' . (int) $this->limit($field) . '"' . (isset($field['placeholder']) ? ' placeholder="' . H::e($field['placeholder']) . '"' : '');
		$label = '<label for="' . H::e($id) . '"' . (($field['hideLabel'] ?? false) ? ' class="hidden-label"' : '') . '>' . H::e($field['label']) . '</label>';
		$control = match ($type) {
			'textarea' => '<textarea rows="6"' . $attributes . $text . '>' . H::e($value) . '</textarea>',
			'select' => '<select' . $attributes . '><option value="">' . H::e($field['placeholder'] ?? 'Select…') . '</option>'
				. implode('', array_map(
					static fn(int|string $key, string $shown) => '<option value="' . H::e((string) $key) . '"' . ((string) $key === $value ? ' selected' : '') . '>' . H::e($shown) . '</option>',
					array_keys($field['options'] ?? []),
					array_values($field['options'] ?? []),
				)) . '</select>',
			'checkbox' => '<input type="checkbox" value="yes"' . $attributes . ($value === 'yes' ? ' checked' : '') . '>',
			default => '<input type="' . (in_array($type, ['email', 'tel'], true) ? $type : 'text') . '"' . $attributes . $text . ' value="' . H::e($value) . '">',
		};
		$classes = 'field' . (($field['width'] ?? '') === 'half' ? ' half' : '') . ($type === 'checkbox' ? ' checkbox' : '');

		return '<div class="' . $classes . '">' . ($type === 'checkbox' ? $control . $label : $label . $control)
			. ($error === null ? '' : '<p class="field-error" id="' . H::e($id) . '-error">' . H::e($error) . '</p>') . '</div>';
	}

	private function limit(array $field): int
	{
		return $field['maxLength'] ?? ($field['type'] === 'textarea' ? 10000 : 255);
	}

	/**
	 * Handles a POST to a page that holds the named forms. Returns the HTTP status:
	 * 303 when the visitor should be sent back to the page, otherwise the status to show it with.
	 *
	 * @param list<string>         $onPage
	 * @param array<string, mixed> $post
	 */
	public function submit(array $onPage, array $post, string $address, int $length): int
	{
		// FRM-1
		if ($length > self::MAX_REQUEST) {
			return 413;
		}
		foreach ($post as $value) {
			if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
				return 400;
			}
		}
		$name = $post['pluma_form'] ?? '';
		$form = in_array($name, $onPage, true) ? $this->instance($name) : null;
		if ($form === null || $this->unavailable($form) !== null) {
			return 400;
		}
		$values = [];
		foreach ($form['fields'] as $field) {
			$values[$field['name']] = trim(str_replace("\r\n", "\n", $post[$field['name']] ?? ''));
		}
		$refuse = function (int $status, string $message, array $errors = []) use ($name, $values): int {
			$this->state[$name] = ['values' => $values, 'errors' => $errors, 'status' => $message];

			return $status;
		};

		// FRM-2
		if (! $this->withinLimit($address)) {
			return $refuse(429, 'Too many messages in a short time. Please try again later.');
		}
		// FRM-3: a token works once, for an hour.
		$tokens = $this->session->get('pluma_tokens') ?? [];
		$token = $post['pluma_token'] ?? '';
		$issued = $tokens[$token] ?? null;
		unset($tokens[$token]);
		$this->session->set('pluma_tokens', $tokens ?: null);
		if ($issued === null || time() - $issued > 3600) {
			return $refuse(403, 'This form expired. Please send it again.');
		}
		// FRM-4
		if (($post[self::TRAP] ?? '') !== '') {
			error_log("Pluma CMS: form {$name}: dropped a submission that filled the hidden field");

			return $this->succeeded($name);
		}
		// FRM-5
		$errors = $this->errors($form['fields'], $values);
		if ($errors !== []) {
			return $refuse(422, 'Please correct the fields below.', $errors);
		}
		$flags = [];
		// FRM-6
		if (isset($form['turnstileSiteKey'])) {
			$passed = ($this->verify ?? self::turnstile(...))((string) $this->env->get('PLUMA_TURNSTILE_SECRET'), $post['cf-turnstile-response'] ?? '', $address);
			if ($passed === false) {
				return $refuse(422, 'The check that you are a person failed. Please try again.');
			}
			if ($passed === null) {
				$flags[] = 'unverified';
			}
		}
		// FRM-7
		$all = mb_strtolower(implode("\n", $values));
		if (time() - $issued < 3 || preg_match_all('~https?://~', $all) > 1
			|| preg_match('~\b(seo|backlinks?|guest post|rank(ing)? (higher|on google)|casino|crypto investment|web design services)\b~', $all) === 1) {
			$flags[] = 'possible spam';
		}

		// FRM-8: plain text, as typed; the visitor is the Reply-To, never the sender.
		$body = '';
		$replyTo = null;
		foreach ($form['fields'] as $field) {
			$value = $values[$field['name']];
			if ($field['type'] === 'select') {
				$value = $field['options'][$value] ?? $value;
			} elseif ($field['type'] === 'checkbox') {
				$value = $value === 'yes' ? 'Yes' : 'No';
			} elseif ($field['type'] === 'email' && $value !== '') {
				$replyTo ??= $value;
			}
			$body .= $field['label'] . ':' . ($field['type'] === 'textarea' ? "\n" : ' ') . $value . "\n\n";
		}
		$body .= '-- ' . "\n" . 'Sent from ' . $this->site->url . "\n";
		$subject = ($flags === [] ? '' : '[' . implode(', ', $flags) . '] ') . ($form['subject'] ?? 'New message from ' . $this->site->get('name', ''));
		$subject = str_replace(["\r", "\n"], ' ', $subject);

		// FRM-9
		try {
			$this->send ??= Mailer::from($this->env)->send(...);
			($this->send)($form['recipient'], $subject, $body, $replyTo);
		} catch (Throwable $error) {
			error_log("Pluma CMS: form {$name} could not send: {$error->getMessage()}");

			return $refuse(503, 'Your message could not be sent. Please try again later.');
		}

		return $this->succeeded($name);
	}

	/** FRM-10: the success message shows after a redirect, so reloading sends nothing. */
	private function succeeded(string $name): int
	{
		$this->session->set('pluma_sent', [$name => true] + ($this->session->get('pluma_sent') ?? []));

		return 303;
	}

	/**
	 * @param list<array<string, mixed>> $fields
	 * @param array<string, string>      $values
	 * @return array<string, string>
	 */
	private function errors(array $fields, array $values): array
	{
		$errors = [];
		foreach ($fields as $field) {
			$value = $values[$field['name']];
			$error = match (true) {
				$value === '' => ($field['required'] ?? false) ? 'This field is required.' : null,
				mb_strlen($value) > $this->limit($field) => 'This is too long.',
				$field['type'] !== 'textarea' && str_contains($value, "\n") => 'This must be a single line.',
				$field['type'] === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false => 'Enter an email address.',
				$field['type'] === 'tel' && preg_match('~^[0-9 +().x/-]{5,30}$~i', $value) !== 1 => 'Enter a phone number.',
				$field['type'] === 'select' && ! array_key_exists($value, $field['options'] ?? []) => 'Choose one of the options.',
				$field['type'] === 'checkbox' && $value !== 'yes' => 'Not a valid value.',
				default => null,
			};
			if ($error !== null) {
				$errors[$field['name']] = $error;
			}
		}

		return $errors;
	}

	/** Three submissions in ten minutes for each address, counted under a lock. */
	private function withinLimit(string $address): bool
	{
		$dir = $this->rateDir ?? sys_get_temp_dir() . '/pluma-rate-' . substr(hash('sha256', $this->site->root), 0, 16);
		$handle = (is_dir($dir) || @mkdir($dir, 0o700)) ? @fopen($dir . '/' . hash('sha256', $address), 'c+') : false;
		if ($handle === false || ! flock($handle, LOCK_EX)) {
			error_log("Pluma CMS: cannot count submissions in {$dir}; refusing them");

			return false;
		}
		$now = time();
		$times = array_values(array_filter(array_map('intval', explode("\n", (string) stream_get_contents($handle))), static fn(int $t) => $t > $now - 600));
		$allowed = count($times) < 3;
		if ($allowed) {
			$times[] = $now;
			ftruncate($handle, 0);
			rewind($handle);
			fwrite($handle, implode("\n", $times));
		}
		fclose($handle);

		return $allowed;
	}

	private static function turnstile(string $secret, string $response, string $address): ?bool
	{
		$answer = @file_get_contents(self::TURNSTILE . '/turnstile/v0/siteverify', false, stream_context_create(['http' => [
			'method' => 'POST', 'timeout' => 5, 'header' => 'Content-Type: application/x-www-form-urlencoded',
			'content' => http_build_query(['secret' => $secret, 'response' => $response, 'remoteip' => $address]),
		]]));
		$data = $answer === false ? null : json_decode($answer, true);

		return is_array($data) && isset($data['success']) ? $data['success'] === true : null;
	}
}
