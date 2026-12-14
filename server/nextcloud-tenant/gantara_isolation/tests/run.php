<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Unit tests for the pure parts of the app; no Nextcloud needed:
 *   php tests/run.php
 * With a Nextcloud tree next to it (e.g. inside the image), the share XML is also read back
 * through Sabre and OCA\DAV\DAV\Sharing\Xml\ShareRequest:
 *   php tests/run.php /var/www/html
 * The behaviour against a live instance is covered by scripts/audit-app-isolation.ps1.
 */

require __DIR__ . '/../lib/Service/Rule.php';
require __DIR__ . '/../lib/Service/TalkRule.php';
require __DIR__ . '/../lib/Service/CollabRule.php';
require __DIR__ . '/../lib/Service/FreeRule.php';

use OCA\GantaraIsolation\Service\Rule;
use OCA\GantaraIsolation\Service\TalkRule;
use OCA\GantaraIsolation\Service\CollabRule;
use OCA\GantaraIsolation\Service\FreeRule;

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

// CollabRule: Polls
check('polls user share', ['user', 'bob'], CollabRule::pollShare('user', 'bob'));
check('polls group share', ['group', 'gid-b'], CollabRule::pollShare('group', 'gid-b'));
foreach (['public', 'email', 'contact', 'external', 'circle', 'contactGroup', 'admin', 'User', ''] as $t) {
	check("polls refused kind {$t}", null, CollabRule::pollShare($t, 'x'));
}
check('polls type not a string', null, CollabRule::pollShare(['user'], 'bob'));
check('polls id not scalar', null, CollabRule::pollShare('user', ['bob']));
check('polls numeric id kept as string', ['user', '42'], CollabRule::pollShare('user', 42));
check('polls open', true, CollabRule::pollOpensToAll(['access' => 'open']));
check('polls private', false, CollabRule::pollOpensToAll(['access' => 'private']));
check('polls no access key', false, CollabRule::pollOpensToAll(['title' => 'x']));
check('polls config not array', false, CollabRule::pollOpensToAll('open'));

// CollabRule: Forms
check('forms owner', 'bob', CollabRule::formsNewOwner(['ownerId' => 'bob']));
check('forms owner absent', null, CollabRule::formsNewOwner(['title' => 'x']));
check('forms owner not scalar', '', CollabRule::formsNewOwner(['ownerId' => ['bob']]));
check('forms owner null', '', CollabRule::formsNewOwner(['ownerId' => null]));
check('forms pairs not array', null, CollabRule::formsNewOwner('bob'));
check('forms show to all', true, CollabRule::formsOpensToAll(['access' => ['showToAllUsers' => true, 'permitAllUsers' => false]]));
check('forms permit all', true, CollabRule::formsOpensToAll(['access' => ['permitAllUsers' => 1]]));
check('forms access closed', false, CollabRule::formsOpensToAll(['access' => ['showToAllUsers' => false, 'permitAllUsers' => false]]));
check('forms access not array', false, CollabRule::formsOpensToAll(['access' => 'all']));
check('forms no access', false, CollabRule::formsOpensToAll(['title' => 'x']));

// CollabRule: Tables user/group columns
check('tables column type', true, CollabRule::asksForUsergroupColumn(['tableId' => 1, 'type' => 'usergroup']));
check('tables column type case', true, CollabRule::asksForUsergroupColumn(['type' => ' UserGroup ']));
check('tables text column', false, CollabRule::asksForUsergroupColumn(['tableId' => 1, 'type' => 'text']));
check('tables scheme', true, CollabRule::asksForUsergroupColumn(['title' => 't', 'columns' => [['type' => 'text'], ['type' => 'usergroup', 'title' => 'who']]]));
check('tables columnsConfig', true, CollabRule::asksForUsergroupColumn(['columnsConfig' => [['action' => 'new', 'type' => 'usergroup']]]));
check('tables columnsConfig as JSON', true, CollabRule::asksForUsergroupColumn(['columnsConfig' => '[{"action":"new","type":"usergroup"}]']));
check('tables JSON object', true, CollabRule::asksForUsergroupColumn(['scheme' => ' {"columns":[{"type":"usergroup"}]}']));
check('tables word in a cell', false, CollabRule::asksForUsergroupColumn(['data' => ['5' => 'usergroup']]));
check('tables word as a key', false, CollabRule::asksForUsergroupColumn(['usergroup' => 'x']));
check('tables usergroupDefault on another column', false, CollabRule::asksForUsergroupColumn(['type' => 'text', 'usergroupDefault' => '[]']));
check('tables not JSON', false, CollabRule::asksForUsergroupColumn(['data' => ['5' => '[link](https://x)']]));
check('tables share receiverType', false, CollabRule::asksForUsergroupColumn(['receiverType' => 'user', 'nodeType' => 'table']));
check('tables context node type int', false, CollabRule::asksForUsergroupColumn(['nodes' => [['id' => 1, 'type' => 0]]]));
$deep = ['type' => 'usergroup'];
for ($i = 0; $i < 12; $i++) {
	$deep = ['x' => $deep];
}
check('tables too deep is refused', true, CollabRule::asksForUsergroupColumn($deep));
check('tables empty', false, CollabRule::asksForUsergroupColumn([]));

// shareAGroup
check('common group', true, Rule::shareAGroup(['a', 'fam'], ['b', 'fam'], []));
check('no common group', false, Rule::shareAGroup(['a'], ['b'], []));
check('only excluded group in common', false, Rule::shareAGroup(['a', 'all'], ['b', 'all'], ['all']));
check('excluded plus a real one', true, Rule::shareAGroup(['a', 'all', 'fam'], ['b', 'all', 'fam'], ['all']));
check('no groups at all', false, Rule::shareAGroup([], [], []));

// normalizePath
check('collapse slashes', 'files/b/x', Rule::normalizePath('/files//b///x/'));
check('dot segments', 'files/b', Rule::normalizePath('files/a/../b/.'));
check('dotdot above root', 'b', Rule::normalizePath('../../b'));

$collections = [
	'principals/users' => Rule::KIND_USER,
	'principals/groups' => Rule::KIND_GROUP,
	'calendars' => Rule::KIND_USER,
	'addressbooks/users' => Rule::KIND_USER,
	'files' => Rule::KIND_USER,
];
check('principal', [Rule::KIND_USER, 'bob'], Rule::principalOf('principals/users/bob', $collections));
check('proxy child', [Rule::KIND_USER, 'bob'], Rule::principalOf('principals/users/bob/calendar-proxy-write', $collections));
check('calendar home', [Rule::KIND_USER, 'bob'], Rule::principalOf('calendars/bob/personal/x.ics', $collections));
check('address book home', [Rule::KIND_USER, 'bob'], Rule::principalOf('addressbooks/users/bob/contacts', $collections));
check('group', [Rule::KIND_GROUP, 'fam ily'], Rule::principalOf('principals/groups/fam ily', $collections));
check('double slash', [Rule::KIND_USER, 'bob'], Rule::principalOf('files//bob/a', $collections));
check('dotdot into another home', [Rule::KIND_USER, 'bob'], Rule::principalOf('files/me/../bob', $collections));
check('collection itself', null, Rule::principalOf('principals/users', $collections));
check('collection with slash', null, Rule::principalOf('calendars/', $collections));
check('root', null, Rule::principalOf('', $collections));
check('system address book', null, Rule::principalOf('addressbooks/system/system/system', $collections));
check('other root', null, Rule::principalOf('public-calendars/abc', $collections));
check('principals root', null, Rule::principalOf('principals/system/system', $collections));

// shareRequestXml
$xml = Rule::shareRequestXml(
	[
		['href' => 'principal:principals/users/c', 'commonName' => 'C & <c>', 'summary' => null, 'readOnly' => false],
		['href' => 'mailto:d@example.org', 'commonName' => null, 'summary' => 's', 'readOnly' => true],
	],
	['principal:principals/users/b'],
);
$dom = new DOMDocument();
check('xml parses', true, $dom->loadXML($xml));
check('xml root', 'share', $dom->documentElement->localName);
check('xml root ns', 'http://owncloud.org/ns', $dom->documentElement->namespaceURI);
check('xml escapes', 'C & <c>', $dom->getElementsByTagNameNS('http://owncloud.org/ns', 'common-name')->item(0)->textContent);
check('xml read-write once', 1, $dom->getElementsByTagNameNS('http://owncloud.org/ns', 'read-write')->length);
check('xml removes', 1, $dom->getElementsByTagNameNS('http://owncloud.org/ns', 'remove')->length);
check('empty share', true, (new DOMDocument())->loadXML(Rule::shareRequestXml([], [])));

// TalkRule::invitations
check('v4 users and groups', ['users' => ['a', 'b'], 'groups' => ['g'], 'refused' => false],
	TalkRule::invitations(['users' => ['a', 'b'], 'groups' => ['g']], '', ''));
check('legacy invite is a group', ['users' => [], 'groups' => ['g'], 'refused' => false], TalkRule::invitations(null, 'g', 'groups'));
check('legacy invite without source is a group', ['users' => [], 'groups' => ['g'], 'refused' => false], TalkRule::invitations([], 'g', ''));
check('legacy circles refused', true, TalkRule::invitations([], 'c', 'circles')['refused']);
check('emails refused', true, TalkRule::invitations(['emails' => ['x@example.org']], '', '')['refused']);
check('teams refused', true, TalkRule::invitations(['teams' => ['t']], '', '')['refused']);
check('federated refused', true, TalkRule::invitations(['federated_users' => ['a@b']], '', '')['refused']);
check('phones refused', true, TalkRule::invitations(['phones' => ['+32']], '', '')['refused']);
check('unknown kind refused', true, TalkRule::invitations(['robots' => ['r']], '', '')['refused']);
check('empty kinds ignored', false, TalkRule::invitations(['emails' => [], 'users' => []], '', '')['refused']);
check('non-list participants refused', true, TalkRule::invitations('users', '', '')['refused']);
check('non-string id refused', true, TalkRule::invitations(['users' => [['a']]], '', '')['refused']);
check('scalar kind refused', true, TalkRule::invitations(['users' => 'a'], '', '')['refused']);
check('nothing to invite', ['users' => [], 'groups' => [], 'refused' => false], TalkRule::invitations(null, null, null));

// TalkRule::oneToOneTarget
check('one-to-one from invite', 'b', TalkRule::oneToOneTarget('b', ['users' => ['c']]));
check('one-to-one from participants', 'c', TalkRule::oneToOneTarget('', ['users' => ['c']]));
check('one-to-one without target', '', TalkRule::oneToOneTarget(null, null));

// TalkRule::dropUserMentions
$p = [
	'actor' => ['type' => 'user', 'id' => 'me'],
	'mention-user1' => ['type' => 'user', 'id' => 'hidden', 'name' => 'Hidden Name'],
	'mention-user2' => ['type' => 'user', 'id' => 'mate', 'name' => 'Mate'],
	'mention-user3' => ['type' => 'user', 'id' => 'jane doe', 'name' => 'Jane'],
	'mention-call1' => ['type' => 'call', 'id' => 'tok'],
];
[$m, $q] = TalkRule::dropUserMentions('hi {mention-user1} and {mention-user2}, {mention-user3} {mention-call1}', $p, ['mention-user1'], 'hi @hidden and @mate, @"jane doe" @all');
check('drop restores typed text', 'hi @hidden and {mention-user1}, {mention-user2} {mention-call1}', $m);
check('drop renumbers', ['actor', 'mention-user1', 'mention-user2', 'mention-call1'], array_keys($q));
check('drop keeps the right person', 'mate', $q['mention-user1']['id']);
check('drop leaves no name behind', false, str_contains(json_encode($q), 'Hidden Name'));
[$m] = TalkRule::dropUserMentions('{mention-user1} {mention-user2}', ['mention-user1' => ['type' => 'user', 'id' => 'a b'], 'mention-user2' => ['type' => 'user', 'id' => 'c']], ['mention-user1'], '@"a b" @c');
check('drop restores quoted form', '@"a b" {mention-user1}', $m);
[$m, $q] = TalkRule::dropUserMentions('x {mention-user1}', ['mention-user1' => ['type' => 'user', 'id' => 'a']], [], '@a');
check('nothing to drop', ['x {mention-user1}', ['mention-user1' => ['type' => 'user', 'id' => 'a']]], [$m, $q]);
$many = [];
$text = '';
for ($i = 1; $i <= 11; $i++) {
	$many['mention-user' . $i] = ['type' => 'user', 'id' => 'u' . $i];
	$text .= '{mention-user' . $i . '} ';
}
[$m, $q] = TalkRule::dropUserMentions($text, $many, ['mention-user1'], '');
check('renumber past nine', '@u1 {mention-user1} {mention-user2} {mention-user3} {mention-user4} {mention-user5} {mention-user6} {mention-user7} {mention-user8} {mention-user9} {mention-user10} ', $m);
check('renumber past nine ids', 'u11', $q['mention-user10']['id']);

// TalkRule::talkGroups
check('talk groups sorted with anchor', ['admin', 'gid-a', 'gid-b'], TalkRule::talkGroups(['gid-b', 'gid-a', 'gid-a'], 'admin'));
check('talk groups empty is anchor only', ['admin'], TalkRule::talkGroups([], 'admin'));
check('talk groups trims', ['admin', 'g'], TalkRule::talkGroups([' g '], 'admin'));
check('talk groups not a list', null, TalkRule::talkGroups('gid-a', 'admin'));
check('talk groups blank id', null, TalkRule::talkGroups([''], 'admin'));
check('talk groups non-string', null, TalkRule::talkGroups([1], 'admin'));

$root = $argv[1] ?? null;
if ($root !== null) {
	require $root . '/3rdparty/autoload.php';
	require $root . '/apps/dav/lib/DAV/Sharing/Plugin.php';
	require $root . '/apps/dav/lib/DAV/Sharing/Xml/ShareRequest.php';
	$service = new Sabre\Xml\Service();
	$service->elementMap['{http://owncloud.org/ns}share'] = OCA\DAV\DAV\Sharing\Xml\ShareRequest::class;
	$parsed = $service->parse($xml, null, $rootName);
	check('sabre root', '{http://owncloud.org/ns}share', $rootName);
	check('sabre set', [
		['href' => 'principal:principals/users/c', 'commonName' => 'C & <c>', 'summary' => null, 'readOnly' => false],
		['href' => 'mailto:d@example.org', 'commonName' => null, 'summary' => 's', 'readOnly' => true],
	], $parsed->set);
	check('sabre remove', ['principal:principals/users/b'], $parsed->remove);
}

// --- booking-page group list ---------------------------------------------------------------
check('booking: admin always on', true, CollabRule::onGroupList(['admin'], [], 'admin'));
check('booking: listed team group', true, CollabRule::onGroupList(['gid-team', 'mail'], ['admin', 'gid-team'], 'admin'));
check('booking: other plan', false, CollabRule::onGroupList(['gid-family'], ['admin', 'gid-team'], 'admin'));
check('booking: no groups', false, CollabRule::onGroupList([], ['admin', 'gid-team'], 'admin'));
check('booking: unreadable list is admin only', false, CollabRule::onGroupList(['gid-team'], 'gid-team', 'admin'));
check('booking: junk entries ignored', false, CollabRule::onGroupList(['1'], [1, null, ['gid'], ''], 'admin'));
check('booking: empty gid never matches', false, CollabRule::onGroupList([''], [''], 'admin'));

// --- public-sharing floor (FreePlan) --------------------------------------------------------
$gb = 1024 ** 3;
foreach ([3 => true, 4 => true, 6 => true, 9 => true, 0 => false, 1 => false, 7 => false, 10 => false, 12 => false] as $type => $out) {
	check("free: share type {$type} leaves the instance", $out, FreeRule::leavesInstance($type));
}
check('free: 5 GB under a 10 GB floor', true, FreeRule::belowFloor(5 * $gb, false, 10 * $gb));
check('free: instance default 1 GB', true, FreeRule::belowFloor(1 * $gb, false, 10 * $gb));
check('free: zero quota', true, FreeRule::belowFloor(0, false, 10 * $gb));
check('free: exactly the floor', false, FreeRule::belowFloor(10 * $gb, false, 10 * $gb));
check('free: 200 GB', false, FreeRule::belowFloor(200 * $gb, false, 10 * $gb));
check('free: float quota above', false, FreeRule::belowFloor(2048.0 * $gb, false, 10 * $gb));
check('free: unlimited', false, FreeRule::belowFloor(null, true, 10 * $gb));
check('free: unreadable quota is below', true, FreeRule::belowFloor(null, false, 10 * $gb));

echo "{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);
