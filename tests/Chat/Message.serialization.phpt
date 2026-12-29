<?php declare(strict_types=1);

// The library does not persist conversations, but its message format must not stand in
// the way of anyone who wants to. This test guards that; it is not a public API promise.

use AIAccess\Chat\{ReasoningPart, Role, TextPart};
use AIAccess\Media;
use Tester\Assert;
use Tests\Support\FakeHttpClient;

require __DIR__ . '/../bootstrap.php';


function claudeChat(): AIAccess\Provider\Claude\Chat
{
	return (new AIAccess\Provider\Claude\Client('key', new FakeHttpClient))->createChat('claude-sonnet-5');
}


test('a history survives serialize() and builds an identical payload', function () {
	$chat = claudeChat();
	$chat->setSystemInstruction('Be brief.');
	$chat->addMessage('Question', Role::User);
	$chat->addMessage([
		new ReasoningPart('thought', 'claude', ['type' => 'thinking', 'thinking' => 'thought', 'signature' => 'SIG']),
		new TextPart('Answer', 'claude', ['type' => 'text', 'text' => 'Answer']),
	], Role::Model);
	$chat->addMessage('Follow-up', Role::User);
	$before = $chat->buildPayload();

	$restored = unserialize(serialize($chat->getMessages()));

	$replay = claudeChat();
	$replay->setSystemInstruction('Be brief.');
	foreach ($restored as $message) {
		$replay->addMessage($message->getParts(), $message->getRole());
	}

	Assert::equal($before, $replay->buildPayload());
	Assert::same('SIG', $replay->buildPayload()['messages'][1]['content'][0]['signature']);
});


test('media survives serialization', function () {
	$media = Media::fromBinary("\x00binary\xff", 'image/png');
	$restored = unserialize(serialize(new AIAccess\Chat\Message($media, Role::User)));

	$part = $restored->getParts()[0];
	Assert::type(Media::class, $part);
	Assert::same("\x00binary\xff", $part->getData());
	Assert::same('image/png', $part->getMimeType());
	Assert::same(base64_encode("\x00binary\xff"), $part->getBase64());
});


test('a picture stored without what came beside it is read as well', function () {
	$media = unserialize(
		'O:14:"AIAccess\Media":5:{s:22:"' . "\0AIAccess\\Media\0base64" . '";N;s:20:"' . "\0AIAccess\\Media\0data" . '";s:3:"PNG";'
		. 's:24:"' . "\0AIAccess\\Media\0mimeType" . '";s:9:"image/png";s:27:"' . "\0AIAccess\\Media\0rawResponse" . '";N;'
		. 's:24:"' . "\0AIAccess\\Media\0fileName" . '";N;}',
	);

	Assert::same('PNG', $media->getData());
	Assert::same([], $media->getExtra('gemini'));
});


test('a text stored without the mark of a continued one is read as well', function () {
	$part = 'O:22:"AIAccess\Chat\TextPart":3:{s:4:"text";s:%d:"%s";s:8:"provider";N;s:3:"raw";N;}';
	$parts = unserialize('a:2:{i:0;' . sprintf($part, 3, 'one') . 'i:1;' . sprintf($part, 3, 'two') . '}');

	Assert::same("one\ntwo", (new AIAccess\Chat\Message($parts, Role::Model))->getText());
});
