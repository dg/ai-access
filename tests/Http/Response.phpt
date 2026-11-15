<?php declare(strict_types=1);

use AIAccess\Http\Response;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('Response header lookup (case-insensitive)', function () {
	$headers = [
		'content-type' => ['application/json'],
		'x-rate-limit' => ['100'],
		'set-cookie' => ['a=1', 'b=2'],
	];

	$response = new Response(200, $headers, []);

	Assert::same('application/json', $response->getHeader('Content-Type'));
	Assert::same('application/json', $response->getHeader('content-type'));
	Assert::same('a=1', $response->getHeader('Set-Cookie'));
	Assert::same(['a=1', 'b=2'], $response->getHeaders('Set-Cookie'));
	Assert::null($response->getHeader('X-Not-Present'));
	Assert::same([], $response->getHeaders('X-Not-Present'));
});
