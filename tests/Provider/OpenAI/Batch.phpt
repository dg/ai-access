<?php declare(strict_types=1);

use AIAccess\Chat\Role;
use AIAccess\LogicException;
use AIAccess\Provider\OpenAI\{Batch, Client};
use Tester\Assert;
use Tests\Support\FakeHttpClient;

require __DIR__ . '/../../bootstrap.php';


test('addChat throws exception for duplicate IDs', function () {
	$modelName = 'gpt-4o';
	$customId = 'duplicate-id';

	$clientMock = Mockery::mock(Client::class);
	$batch = new Batch($clientMock);

	// Add first chat with this ID
	$batch->addChat($customId, $modelName);

	// Try to add second chat with same ID, should throw exception
	Assert::exception(
		fn() => $batch->addChat($customId, $modelName),
		LogicException::class,
		"Request with custom ID '{$customId}' already exists in this batch.",
	);
});


test('submit throws exception for empty batch', function () {
	$clientMock = Mockery::mock(Client::class);
	$batch = new Batch($clientMock);

	Assert::exception(
		fn() => $batch->submit(),
		LogicException::class,
		'Cannot submit batch job: No requests added.',
	);
});


test('submit uploads one line per chat and creates the job with the metadata', function () {
	$http = (new FakeHttpClient)->queue(['id' => 'file-1'])->queue(['id' => 'batch-123456', 'status' => 'validating']);
	$batch = (new Client('key', $http))->createBatch();
	$batch->addChat('chat-1', 'gpt-4o')->setSystemInstruction('You are a helpful assistant')->addMessage('Hello GPT', Role::User);
	$batch->addChat('chat-2', 'gpt-4o')->addMessage('Another message', Role::User);
	$batch->setMetadata(['user_id' => '12345']);

	$response = $batch->submit();

	$lines = array_map(fn($line) => json_decode($line, associative: true), explode("\n", trim($http->uploads[0]['file'])));
	Assert::same(['chat-1', 'chat-2'], array_column($lines, 'custom_id'));
	Assert::same('POST', $lines[0]['method']);
	Assert::same('/v1/responses', $lines[0]['url']);
	Assert::same('gpt-4o', $lines[0]['body']['model']);
	Assert::same('You are a helpful assistant', $lines[0]['body']['instructions']);

	Assert::same('https://api.openai.com/v1/batches', $http->lastRequest()['url']);
	Assert::same('/v1/responses', $http->lastPayload()['endpoint']);
	Assert::same('file-1', $http->lastPayload()['input_file_id']);
	Assert::same(['user_id' => '12345'], $http->lastPayload()['metadata']);
	Assert::same('batch-123456', $response->getId());
});


test('one input file is one model', function () {
	$batch = new Batch(Mockery::mock(Client::class));
	$batch->addChat('a', 'gpt-5.6-luna');

	Assert::exception(
		fn() => $batch->addChat('b', 'gpt-5.1'),
		LogicException::class,
		"A batch runs on a single model, got 'gpt-5.6-luna' and 'gpt-5.1'.",
	);
});


test('the model is checked once more at submit, before anything is uploaded', function () {
	$http = new FakeHttpClient;
	$batch = (new Client('key', $http))->createBatch();
	$batch->addChat('a', 'gpt-5.6-luna')->addMessage('x', Role::User);
	$batch->addChat('b', 'gpt-5.6-luna')->setModel('gpt-5.1')->addMessage('y', Role::User);

	Assert::exception(
		fn() => $batch->submit(),
		LogicException::class,
		"A batch runs on a single model, got 'gpt-5.6-luna' and 'gpt-5.1'.",
	);
	Assert::same(0, $http->count());
});


test('a request is added to the model the others have now, not to the one they came with', function () {
	$batch = (new Client('key', new FakeHttpClient))->createBatch();
	$batch->addChat('a', 'gpt-5.6-luna')->setModel('gpt-5.1');
	Assert::same('gpt-5.1', $batch->addChat('b', 'gpt-5.1')->getModel());

	Assert::exception(
		fn() => $batch->addChat('c', 'gpt-5.6-luna'),
		AIAccess\LogicException::class,
		"A batch runs on a single model, got 'gpt-5.1' and 'gpt-5.6-luna'.",
	);
});


test('a custom id made of digits stays a string on the way out and back', function () {
	$http = (new FakeHttpClient)->queue(['id' => 'file'])->queue(['id' => 'batch', 'status' => 'validating']);
	$client = new Client('key', $http);
	$batch = $client->createBatch();
	foreach (['0', '42', '0042'] as $id) {
		$batch->addChat($id, 'gpt-5.6-luna')->addMessage('x', Role::User);
	}
	$batch->submit();
	$ids = array_map(fn(string $line) => json_decode($line)->custom_id, explode("\n", trim($http->uploads[0]['file'])));
	Assert::same(['0', '42', '0042'], $ids);

	// a job sent by an older version has its ids as numbers
	$line = fn(mixed $id) => json_encode(['custom_id' => $id, 'response' => ['status_code' => 500]]) . "\n";
	$http->queueStream([$line(42) . $line('0')]);
	$job = new AIAccess\Provider\OpenAI\BatchResponse($client, ['id' => 'b', 'status' => 'completed', 'output_file_id' => 'f']);
	$ids = [];
	foreach ($job->getResults() as $result) {
		$ids[] = $result->customId;
	}
	Assert::same(['42', '0'], $ids);
});
