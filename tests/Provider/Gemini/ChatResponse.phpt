<?php declare(strict_types=1);

use AIAccess\Chat\{FinishReason, Usage};
use AIAccess\Provider\Gemini\ChatResponse;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';


test('ChatResponse parses standard text response', function () {
	$responseText = 'This is a Gemini response';
	$rawResponse = [
		'candidates' => [
			[
				'content' => [
					'parts' => [
						['text' => $responseText],
					],
				],
				'finishReason' => 'STOP',
			],
		],
	];

	$response = new ChatResponse($rawResponse);

	Assert::same($responseText, $response->getText());
	Assert::same(FinishReason::Complete, $response->getFinishReason());
	Assert::same('STOP', $response->getRawFinishReason());
	Assert::same($rawResponse, $response->getRawResponse());
});


test('ChatResponse parses multipart text response', function () {
	$rawResponse = [
		'candidates' => [
			[
				'content' => [
					'parts' => [
						['text' => 'Part 1'],
						['text' => 'Part 2'],
					],
				],
				'finishReason' => 'STOP',
			],
		],
	];

	$response = new ChatResponse($rawResponse);

	// parts are slices of one continuous answer, so nothing is inserted between them
	Assert::same('Part 1Part 2', $response->getText());
});


test('ChatResponse handles finish reasons correctly', function () {
	$testCases = [
		['finishReason' => 'STOP', 'expected' => FinishReason::Complete],
		['finishReason' => 'MAX_TOKENS', 'expected' => FinishReason::TokenLimit],
		['finishReason' => 'SAFETY', 'expected' => FinishReason::ContentFiltered],
		['finishReason' => 'RECITATION', 'expected' => FinishReason::ContentFiltered],
		['finishReason' => 'PROHIBITED_CONTENT', 'expected' => FinishReason::ContentFiltered],
		['finishReason' => 'OTHER_REASON', 'expected' => FinishReason::Unknown],
		// Test missing finishReason
		['no_finish_reason' => true, 'expected' => FinishReason::Unknown],
	];

	foreach ($testCases as $testCase) {
		$rawResponse = [
			'candidates' => [
				[
					'content' => [
						'parts' => [
							['text' => 'Test text'],
						],
					],
				],
			],
		];

		if (!($testCase['no_finish_reason'] ?? false)) {
			$rawResponse['candidates'][0]['finishReason'] = $testCase['finishReason'];
		}

		$response = new ChatResponse($rawResponse);
		Assert::same($testCase['expected'], $response->getFinishReason());
	}
});


test('ChatResponse correctly extracts usage information', function () {
	$promptTokens = 15;
	$candidatesTokens = 25;

	$rawResponse = [
		'candidates' => [
			[
				'content' => [
					'parts' => [
						['text' => 'Response'],
					],
				],
				'finishReason' => 'STOP',
			],
		],
		'usageMetadata' => [
			'promptTokenCount' => $promptTokens,
			'candidatesTokenCount' => $candidatesTokens,
			'totalTokenCount' => $promptTokens + $candidatesTokens,
		],
	];

	$response = new ChatResponse($rawResponse);
	$usage = $response->getUsage();

	Assert::type(Usage::class, $usage);
	Assert::same($promptTokens, $usage->inputTokens);
	Assert::same($candidatesTokens, $usage->outputTokens);
	Assert::null($usage->reasoningTokens);
	Assert::same($rawResponse['usageMetadata'], $usage->raw);
});


test('ChatResponse returns null usage when not provided', function () {
	$rawResponse = [
		'candidates' => [
			[
				'content' => [
					'parts' => [
						['text' => 'Response'],
					],
				],
				'finishReason' => 'STOP',
			],
		],
		// No usageMetadata field
	];

	$response = new ChatResponse($rawResponse);
	Assert::null($response->getUsage());
});


test('a blocked prompt is reported as filtered', function () {
	$rawResponse = [
		'promptFeedback' => [
			'blockReason' => 'SAFETY',
			'safetyRatings' => [
				[
					'category' => 'HARM_CATEGORY_DANGEROUS_CONTENT',
					'probability' => 'HIGH',
				],
			],
		],
		'candidates' => [], // Empty candidates
	];

	$response = new ChatResponse($rawResponse);
	Assert::same('', $response->getText());
	Assert::same(FinishReason::ContentFiltered, $response->getFinishReason());
});


test('ChatResponse handles empty content parts', function () {
	$testCases = [
		// Empty parts array
		[
			'raw' => [
				'candidates' => [
					[
						'content' => [
							'parts' => [],
						],
						'finishReason' => 'STOP',
					],
				],
			],
			'expected' => '',
		],
		// Parts with no text field
		[
			'raw' => [
				'candidates' => [
					[
						'content' => [
							'parts' => [
								['otherField' => 'value'],
							],
						],
						'finishReason' => 'STOP',
					],
				],
			],
			'expected' => '',
		],
		// Empty candidates array
		[
			'raw' => [
				'candidates' => [],
			],
			'expected' => '',
		],
	];

	foreach ($testCases as $testCase) {
		$response = new ChatResponse($testCase['raw']);
		Assert::same($testCase['expected'], $response->getText());
	}
});


test('ChatResponse handles malformed response gracefully', function () {
	$testCases = [
		// Missing candidates
		[
			'raw' => ['other' => 'data'],
			'expected' => '',
		],
		// Missing content
		[
			'raw' => [
				'candidates' => [
					['finishReason' => 'STOP'],
				],
			],
			'expected' => '',
		],
	];

	foreach ($testCases as $testCase) {
		$response = new ChatResponse($testCase['raw']);
		Assert::same($testCase['expected'], $response->getText());
	}
});


test('an image in the answer survives as a media part', function () {
	$response = new ChatResponse(['candidates' => [['content' => ['parts' => [
		['text' => 'Here you are:'],
		['inlineData' => ['mimeType' => 'image/jpeg', 'data' => base64_encode('JPEGDATA')]],
	]]]]]);

	$media = $response->getMessage()->getMedia();
	Assert::count(1, $media);
	Assert::same('JPEGDATA', $media[0]->getData());
	Assert::same('image/jpeg', $media[0]->getMimeType());
	Assert::same('Here you are:', $response->getText());

	// the raw response is the whole answer, not just the part that carried the bytes
	Assert::same($response->getRawResponse(), $media[0]->getRawResponse());
});


test('inline data that is not base64 is skipped, the text answer survives', function () {
	$response = new ChatResponse(['candidates' => [['content' => ['parts' => [
		['text' => 'Here you are:'],
		['inlineData' => ['mimeType' => 'image/png', 'data' => 'not!base64']],
	]]]]]);

	Assert::same([], $response->getMessage()->getMedia());
	Assert::same('Here you are:', $response->getText());
});


test('the message holds the very text of the answer, however it was cut', function () {
	$parts = [
		['text' => 'One sen'],
		['text' => 'tence.', 'thoughtSignature' => 'a'],
		['text' => 'hidden', 'thought' => true],
		['text' => " And\nanother."],
		['text' => '', 'thoughtSignature' => 'b'],
	];
	$http = (new Tests\Support\FakeHttpClient)
		->queue(['candidates' => [['content' => ['parts' => $parts], 'finishReason' => 'STOP']]])
		->queue(['candidates' => [['content' => ['parts' => [['text' => 'ok']]], 'finishReason' => 'STOP']]]);
	$chat = (new AIAccess\Provider\Gemini\Client('key', $http))->createChat('m');
	$response = $chat->sendMessage('Hi');

	Assert::same("One sentence. And\nanother.", $response->getText());
	Assert::same($response->getText(), $response->getMessage()->getText());
	$chat->sendMessage('Go on');
	Assert::same($parts, $http->lastPayload()['contents'][1]['parts']); // and goes back as it came
});


test('a stream, its answer and the message in the history read the same', function () {
	$http = (new Tests\Support\FakeHttpClient)->queueStream([fixtureRaw('gemini/stream.sse.txt')]);
	$chat = (new AIAccess\Provider\Gemini\Client('key', $http))->createChat('m');
	$streamed = '';
	$response = $chat->sendMessage('Hi', onStream: function (string $delta) use (&$streamed) { $streamed .= $delta; });

	Assert::same('one two three', $streamed);
	Assert::same($streamed, $response->getText());
	Assert::same($streamed, $chat->getMessages()[1]->getText());
});
