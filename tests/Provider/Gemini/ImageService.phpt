<?php declare(strict_types=1);

use AIAccess\Media;
use AIAccess\Provider\Gemini\Client;
use Tester\Assert;
use Tests\Support\FakeHttpClient;

require __DIR__ . '/../../bootstrap.php';


function imageResponse(string $binary, string $mime = 'image/png'): array
{
	return ['candidates' => [['content' => ['parts' => [
		['inlineData' => ['mimeType' => $mime, 'data' => base64_encode($binary)]],
	]]]]];
}


test('an image model is asked through the chat endpoint', function () {
	$http = (new FakeHttpClient)->queue(imageResponse('PNGDATA'));
	$image = (new Client('key', $http))->generateImage('a red circle', 'gemini-3.1-flash-image');

	Assert::same('PNGDATA', $image->getData());
	Assert::same('image/png', $image->getMimeType());

	// no dedicated image endpoint exists here, unlike OpenAI and xAI
	Assert::same(
		'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-image:generateContent',
		$http->lastRequest()['url'],
	);
	Assert::same(['IMAGE'], $http->lastPayload()['generationConfig']['responseModalities']);
	Assert::same('a red circle', $http->lastPayload()['contents'][0]['parts'][0]['text']);
});


test('references ride along as ordinary content parts', function () {
	$http = (new FakeHttpClient)->queue(imageResponse('EDITED', 'image/jpeg'));
	$client = new Client('key', $http);

	$image = $client->generateImage('make it winter', 'gemini-3.1-flash-image', [
		Media::fromBinary('REF', 'image/png'),
	]);

	Assert::same('EDITED', $image->getData());
	Assert::same('image/jpeg', $image->getMimeType());

	$parts = $http->lastPayload()['contents'][0]['parts'];
	Assert::same('make it winter', $parts[0]['text']);
	Assert::same(base64_encode('REF'), $parts[1]['inlineData']['data']);
});


test('a text-only answer means the model refused to draw', function () {
	$http = (new FakeHttpClient)->queue([
		'candidates' => [[
			'content' => ['parts' => [['text' => 'I cannot create that image.']]],
			'finishReason' => 'IMAGE_SAFETY',
		]],
	]);

	Assert::exception(
		fn() => (new Client('key', $http))->generateImage('something forbidden', 'gemini-3.1-flash-image'),
		AIAccess\UnexpectedResponseException::class,
		'No image in the response, finish reason IMAGE_SAFETY.',
	);
});


test('data that is not base64 is reported', function () {
	$http = (new FakeHttpClient)->queue(['candidates' => [['content' => ['parts' => [
		['inlineData' => ['mimeType' => 'image/png', 'data' => 'not!base64']],
	]]]]]);

	Assert::exception(
		fn() => (new Client('key', $http))->generateImage('a circle', 'gemini-3.1-flash-image'),
		AIAccess\UnexpectedResponseException::class,
		'Image data is not valid base64.',
	);
});


test('aspect ratio and size travel in the image config', function () {
	$http = (new FakeHttpClient)->queue(imageResponse('PNGDATA'));

	(new Client('key', $http))->generateImage(
		'a red circle',
		'gemini-3.1-flash-image',
		aspectRatio: '16:9',
		imageSize: '2K',
	);

	Assert::same(
		['aspectRatio' => '16:9', 'imageSize' => '2K'],
		$http->lastPayload()['generationConfig']['imageConfig'],
	);
});


test('a draft drawn while thinking is not the picture', function () {
	$part = fn(string $data, array $more) => ['inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode($data)]] + $more;
	$draft = $part('draft', ['thought' => true, 'thoughtSignature' => 'd']);
	$answer = ['candidates' => [['content' => ['parts' => [$draft, $part('final', [])]], 'finishReason' => 'STOP']]];
	$http = (new FakeHttpClient)->queue($answer)->queue($answer)->queue($answer);
	$client = new Client('key', $http);
	Assert::same('final', $client->generateImage('a circle', 'gemini-3-pro-image')->getData());

	// in a chat the draft goes back untouched, but the answer does not show it
	$chat = $client->createChat('gemini-3-pro-image');
	$media = $chat->sendMessage('a circle')->getMessage()->getMedia();
	Assert::same(['final'], array_map(fn($image) => $image->getData(), $media));
	$chat->sendMessage('a bigger one');
	Assert::same($draft, $http->lastPayload()['contents'][1]['parts'][0]);

	$http = (new FakeHttpClient)->queue(['candidates' => [['content' => ['parts' => [$draft]], 'finishReason' => 'STOP']]]);
	Assert::exception(
		fn() => (new Client('key', $http))->generateImage('a circle', 'gemini-3-pro-image'),
		AIAccess\UnexpectedResponseException::class,
		'No image in the response, finish reason STOP.',
	);
});


test('the pictures of a chat go back with the signatures they came with', function () {
	$part = fn(string $data, string $signature) => [
		'inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode($data)],
		'thoughtSignature' => $signature,
	];
	$drawn = [$part('first', 'one'), $part('second', 'two')];
	$http = (new FakeHttpClient)
		->queue(['candidates' => [['content' => ['parts' => $drawn], 'finishReason' => 'STOP']]])
		->queue(imageResponse('third'));
	$chat = (new Client('key', $http))->createChat('gemini-3-pro-image');
	$media = $chat->sendMessage('two circles')->getMessage()->getMedia();
	Assert::same(['first', 'second'], array_map(fn($image) => $image->getData(), $media));
	Assert::same(['thoughtSignature' => 'one'], $media[0]->getExtra('gemini'));
	Assert::same([], $media[0]->getExtra('claude'));

	// the picture the user picked is theirs, the signature belongs to the turn of the model
	$chat->sendMessage(['make this one bigger', $media[1]]);
	[, $model, $user] = $http->lastPayload()['contents'];
	Assert::same($drawn, $model['parts']);
	Assert::same(['inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode('second')]], $user['parts'][1]);

	// nor does another provider get it
	$http = (new FakeHttpClient)->queue(fixture('claude/chat'));
	(new AIAccess\Provider\Claude\Client('key', $http))->createChat('m')->sendMessage(['what is it?', $media[0]]);
	Assert::notContains('one', json_encode($http->lastPayload()['messages'][0]['content'][1]));
});
