<?php declare(strict_types=1);

// dresscode:disable hygiene.defaultArgument -- the named arguments say what the call does

use AIAccess\Chat\Usage;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('getTotalTokens sums input and output', function () {
	Assert::same(150, (new Usage(100, 50))->getTotalTokens());
	Assert::same(100, (new Usage(inputTokens: 100))->getTotalTokens());
	Assert::null((new Usage)->getTotalTokens());
});


test('add() sums counts and keeps null only where neither side knows', function () {
	$a = new Usage(inputTokens: 10, outputTokens: 5, reasoningTokens: null, cacheReadTokens: 3, raw: ['x' => 1]);
	$b = new Usage(inputTokens: 20, outputTokens: null, reasoningTokens: 7, cacheReadTokens: null, raw: ['y' => 2]);

	$sum = $a->add($b);

	Assert::same(30, $sum->inputTokens);
	Assert::same(5, $sum->outputTokens);
	Assert::same(7, $sum->reasoningTokens);
	Assert::same(3, $sum->cacheReadTokens);
	Assert::null($sum->cacheWriteTokens);
	// a merged raw would lie about its origin, so the sum has none
	Assert::same([], $sum->raw);
});


test('the total is the one of the provider, whatever it counts beside the input and the output', function () {
	$usages = [
		// the reasoning stands beside the output here
		'gemini' => [new AIAccess\Provider\Gemini\ChatResponse(['usageMetadata' => [
			'promptTokenCount' => 10,
			'candidatesTokenCount' => 5,
			'thoughtsTokenCount' => 25,
			'totalTokenCount' => 40,
		]]), 40],
		'grok' => [new AIAccess\Provider\Grok\ChatResponse(fixture('grok/chat')), 309], // 195 + 2 and 112 of reasoning
		// the cached tokens stand beside the input here, and no total is reported
		'claude' => [new AIAccess\Provider\Claude\ChatResponse(['usage' => [
			'input_tokens' => 10,
			'output_tokens' => 5,
			'cache_read_input_tokens' => 1000,
			'cache_creation_input_tokens' => 200,
		]]), 1215],
		// and here everything is inside
		'openai' => [new AIAccess\Provider\OpenAI\ChatResponse(fixture('openai/tool-call')), 79],
		'deepseek' => [new AIAccess\Provider\DeepSeek\ChatResponse(fixture('deepseek/thinking')), 102],
	];
	$sum = new Usage;
	foreach ($usages as $provider => [$response, $total]) {
		Assert::same($total, $response->getUsage()->getTotalTokens(), $provider);
		$sum = $sum->add($response->getUsage());
	}
	Assert::same(40 + 309 + 1215 + 79 + 102, $sum->getTotalTokens());
	Assert::same(45, (new Usage(inputTokens: 5))->add($usages['gemini'][0]->getUsage())->getTotalTokens());
});
