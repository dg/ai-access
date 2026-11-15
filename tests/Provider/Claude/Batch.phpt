<?php declare(strict_types=1);

use AIAccess\Chat\Role;
use AIAccess\LogicException;
use AIAccess\Provider\Claude\{Batch, Client};
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';


test('addChat throws exception for duplicate IDs', function () {
	$modelName = 'claude-3-sonnet-20240229';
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


test('each chat becomes one request carrying the payload it would send live', function () {
	$capturedPayload = null;
	$clientMock = Mockery::mock(Client::class);
	$clientMock->expects('callApi')
		->once()
		->with('v1/messages/batches', Mockery::capture($capturedPayload))
		->andReturn(['id' => 'batch-123456', 'processing_status' => 'in_progress']);

	$batch = new Batch($clientMock);
	$chat1 = $batch->addChat('chat-1', 'claude-sonnet-5');
	$chat1->setSystemInstruction('You are a helpful assistant');
	$chat1->addMessage('Hello Claude', Role::User);
	$batch->addChat('chat-2', 'claude-sonnet-5')->addMessage('Another message', Role::User);

	$response = $batch->submit();

	Assert::same(['chat-1', 'chat-2'], array_column($capturedPayload['requests'], 'custom_id'));
	Assert::same($chat1->buildPayload(), $capturedPayload['requests'][0]['params']);
	Assert::same('Another message', $capturedPayload['requests'][1]['params']['messages'][0]['content']);
	Assert::same('batch-123456', $response->getId());
});
