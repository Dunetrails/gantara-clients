<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Unit tests for the pure part of the app; no Nextcloud needed:
 *   php tests/run.php
 * With a Nextcloud tree (e.g. inside the image), also checks that the server classes and methods
 * the listener calls exist:
 *   php tests/run.php /var/www/html
 */

require __DIR__ . '/../lib/Service/Notice.php';

use OCA\GantaraNotice\Service\Notice;

$failures = 0;
$count = 0;
function check(string $name, mixed $expected, mixed $actual): void {
	global $failures, $count;
	$count++;
	if ($expected !== $actual) {
		$failures++;
		fwrite(STDERR, "FAIL {$name}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
	}
}
function text(string $json, string $now, string $lang): ?string {
	return Notice::current($json, strtotime($now), $lang)['text'] ?? null;
}

$n = '{"from":"2026-12-20T08:00:00Z","until":"2026-12-20T20:30:00Z","text":{"en":"Update at 21:00 CET.","nl":"Update om 21:00 CET.","fr":""}}';
check('inside the window, Dutch', 'Update om 21:00 CET.', text($n, '2026-12-20T12:00:00Z', 'nl'));
check('regional language code', 'Update om 21:00 CET.', text($n, '2026-12-20T12:00:00Z', 'nl_BE'));
check('upper-case language code', 'Update om 21:00 CET.', text($n, '2026-12-20T12:00:00Z', 'NL'));
check('empty French falls back to English', 'Update at 21:00 CET.', text($n, '2026-12-20T12:00:00Z', 'fr'));
check('unknown language falls back to English', 'Update at 21:00 CET.', text($n, '2026-12-20T12:00:00Z', 'de'));
check('before from', null, text($n, '2026-12-20T07:59:59Z', 'en'));
check('at from', 'Update at 21:00 CET.', text($n, '2026-12-20T08:00:00Z', 'en'));
check('at until', 'Update at 21:00 CET.', text($n, '2026-12-20T20:30:00Z', 'en'));
check('after until', null, text($n, '2026-12-20T20:30:01Z', 'en'));

check('no window: shown', 'x', text('{"text":{"en":"x"}}', '2026-12-20T12:00:00Z', 'en'));
check('empty window fields: shown', 'x', text('{"from":"","until":"","text":{"en":"x"}}', '2026-12-20T12:00:00Z', 'en'));
check('only until, still running', 'x', text('{"until":"2026-12-21T00:00:00Z","text":{"en":"x"}}', '2026-12-20T12:00:00Z', 'en'));
check('only from, not yet', null, text('{"from":"2026-12-21T00:00:00Z","text":{"en":"x"}}', '2026-12-20T12:00:00Z', 'en'));
check('time with an offset', 'x', text('{"from":"2026-12-20T13:00:00+01:00","text":{"en":"x"}}', '2026-12-20T12:00:00Z', 'en'));
check('unreadable from hides it', null, text('{"from":"next sunday-ish","text":{"en":"x"}}', '2026-12-20T12:00:00Z', 'en'));
check('from of the wrong type hides it', null, text('{"from":17,"text":{"en":"x"}}', '2026-12-20T12:00:00Z', 'en'));

check('the empty notice as shipped', null, text('{"from":"","until":"","text":{"en":"","nl":"","fr":""}}', '2026-12-20T12:00:00Z', 'nl'));
check('only spaces', null, text('{"text":{"en":"  \n "}}', '2026-12-20T12:00:00Z', 'en'));
check('Dutch only, English reader: nothing', null, text('{"text":{"nl":"x"}}', '2026-12-20T12:00:00Z', 'en'));
check('line breaks become one line', 'a b c', text('{"text":{"en":" a\n b\t c "}}', '2026-12-20T12:00:00Z', 'en'));
check('markup is kept as text', '<b>x</b>', text('{"text":{"en":"<b>x</b>"}}', '2026-12-20T12:00:00Z', 'en'));
check('long text is cut', Notice::MAX_TEXT, mb_strlen((string)text('{"text":{"en":"' . str_repeat('é', 900) . '"}}', '2026-12-20T12:00:00Z', 'en')));
check('text of the wrong type', null, text('{"text":{"en":["x"]}}', '2026-12-20T12:00:00Z', 'en'));

check('empty file', null, text('', '2026-12-20T12:00:00Z', 'en'));
check('not JSON', null, text('nope', '2026-12-20T12:00:00Z', 'en'));
check('JSON but not an object', null, text('"x"', '2026-12-20T12:00:00Z', 'en'));
check('no text', null, text('{"from":""}', '2026-12-20T12:00:00Z', 'en'));
check('text not an object', null, text('{"text":"x"}', '2026-12-20T12:00:00Z', 'en'));
check('too large', null, text('{"text":{"en":"x"},"pad":"' . str_repeat('x', Notice::MAX_BYTES) . '"}', '2026-12-20T12:00:00Z', 'en'));

$a = Notice::current('{"text":{"en":"one"}}', 0, 'en');
$b = Notice::current('{"text":{"en":"two"}}', 0, 'en');
check('key is 16 hex characters', 1, preg_match('/^[0-9a-f]{16}$/', $a['key']));
check('key changes with the text', true, $a['key'] !== $b['key']);
check('key is stable', $a['key'], Notice::current('{"text":{"en":" one "}}', 5, 'en')['key']);

$tmp = tempnam(sys_get_temp_dir(), 'notice');
file_put_contents($tmp, '{"text":{"en":"from a file"}}');
check('fromFile reads it', 'from a file', Notice::fromFile($tmp, time(), 'en')['text'] ?? null);
unlink($tmp);
check('fromFile: missing file', null, Notice::fromFile($tmp, time(), 'en'));
check('fromFile: a directory', null, Notice::fromFile(sys_get_temp_dir(), time(), 'en'));

// With a Nextcloud tree: the server API the listener relies on.
if (isset($argv[1])) {
	$root = rtrim($argv[1], '/');
	require $root . '/lib/base.php';
	check('BeforeTemplateRenderedEvent::isLoggedIn', true, method_exists(\OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent::class, 'isLoggedIn'));
	check('BeforeTemplateRenderedEvent::getResponse', true, method_exists(\OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent::class, 'getResponse'));
	check('TemplateResponse::getRenderAs', true, method_exists(\OCP\AppFramework\Http\TemplateResponse::class, 'getRenderAs'));
	check('TemplateResponse::RENDER_AS_USER', true, defined(\OCP\AppFramework\Http\TemplateResponse::class . '::RENDER_AS_USER'));
	check('IInitialState::provideInitialState', true, method_exists(\OCP\AppFramework\Services\IInitialState::class, 'provideInitialState'));
	check('IFactory::findLanguage', true, method_exists(\OCP\L10N\IFactory::class, 'findLanguage'));
	check('Util::addScript', true, method_exists(\OCP\Util::class, 'addScript'));
	check('Util::addStyle', true, method_exists(\OCP\Util::class, 'addStyle'));
}

echo "{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);
