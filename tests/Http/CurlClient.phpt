<?php declare(strict_types=1);

use AIAccess\CommunicationException;
use AIAccess\Http\{CurlClient, CurlMocker, FormData};
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/curl_functions.php';


setUp(fn() => CurlMocker::reset());

test('GET request returns proper response', function () {
	$headers = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n";
	$body = '{"status":"success"}';
	CurlMocker::$response = $headers . $body;
	CurlMocker::$headerSize = strlen($headers);
	CurlMocker::$httpCode = 200;
	CurlMocker::$contentType = 'application/json';

	$client = new CurlClient;
	$response = $client->fetch('https://api.example.com/data');

	Assert::same(200, $response->getStatusCode());
	Assert::same('application/json', $response->getHeader('content-type'));
	Assert::same(['status' => 'success'], $response->getData());
});


test('POST request with JSON data', function () {
	$headers = "HTTP/1.1 201 Created\r\nContent-Type: application/json\r\n\r\n";
	$body = '{"id":123,"name":"Test"}';
	CurlMocker::$response = $headers . $body;
	CurlMocker::$headerSize = strlen($headers);
	CurlMocker::$httpCode = 201;
	CurlMocker::$contentType = 'application/json';

	$client = new CurlClient;
	$payload = ['name' => 'Test', 'description' => 'Test description'];
	$response = $client->fetch('https://api.example.com/items', $payload);

	Assert::same(201, $response->getStatusCode());
	Assert::same(['id' => 123, 'name' => 'Test'], $response->getData());
	Assert::same('POST', CurlMocker::$options[CURLOPT_CUSTOMREQUEST]);
	Assert::same('{"name":"Test","description":"Test description"}', CurlMocker::$options[CURLOPT_POSTFIELDS]);
	Assert::contains('content-type: application/json', CurlMocker::$options[CURLOPT_HTTPHEADER]);
});


test('an empty payload is a JSON object, not a list', function () {
	$headers = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n";
	CurlMocker::$response = $headers . '{}';
	CurlMocker::$headerSize = strlen($headers);
	CurlMocker::$httpCode = 200;
	CurlMocker::$contentType = 'application/json';

	(new CurlClient)->fetch('https://api.example.com/items/1:cancel', []);

	Assert::same('POST', CurlMocker::$options[CURLOPT_CUSTOMREQUEST]);
	Assert::same('{}', CurlMocker::$options[CURLOPT_POSTFIELDS]);
});


test('FormData upload handling', function () {
	$tempFile = getTempDir() . '/upload-test.txt';
	file_put_contents($tempFile, 'Test file content');

	$headers = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n";
	$body = '{"uploaded":true,"file_size":17}';
	CurlMocker::$response = $headers . $body;
	CurlMocker::$headerSize = strlen($headers);
	CurlMocker::$httpCode = 200;
	CurlMocker::$contentType = 'application/json';

	$formData = new FormData;
	$formData->addField('description', 'Test file upload')
		->addFile('file', $tempFile)
		->addFileContent('inline_content', 'Inline content', 'content.txt');

	$client = new CurlClient;
	$response = $client->fetch('https://api.example.com/upload', $formData);

	Assert::same(200, $response->getStatusCode());
	Assert::same(['uploaded' => true, 'file_size' => 17], $response->getData());

	$fields = CurlMocker::$options[CURLOPT_POSTFIELDS];
	Assert::same('Test file upload', $fields['description']);
	Assert::type(CURLFile::class, $fields['file']);
	Assert::same($tempFile, $fields['file']->getFilename());
	Assert::same('upload-test.txt', $fields['file']->getPostFilename());
	Assert::type(CURLStringFile::class, $fields['inline_content']);
	Assert::same('Inline content', $fields['inline_content']->data);
	Assert::same('content.txt', $fields['inline_content']->postname);

	unlink($tempFile);
});


test('Multiple headers with same name', function () {
	$headers = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nSet-Cookie: token=123\r\nSet-Cookie: session=abc\r\n\r\n";
	$body = '{}';
	CurlMocker::$response = $headers . $body;
	CurlMocker::$headerSize = strlen($headers);
	CurlMocker::$httpCode = 200;

	$client = new CurlClient;
	$response = $client->fetch('https://api.example.com/session');

	$cookie = $response->getHeader('set-cookie');
	Assert::same('token=123', $cookie);

	$cookies = $response->getHeaders('set-cookie');
	Assert::type('array', $cookies);
	Assert::count(2, $cookies);
	Assert::contains('token=123', $cookies);
	Assert::contains('session=abc', $cookies);
});


test('Non-JSON response handling', function () {
	$headers = "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\n\r\n";
	$body = 'Plain text response';
	CurlMocker::$response = $headers . $body;
	CurlMocker::$headerSize = strlen($headers);
	CurlMocker::$httpCode = 200;
	CurlMocker::$contentType = 'text/plain';

	$client = new CurlClient;
	$response = $client->fetch('https://api.example.com/text');

	Assert::same('Plain text response', $response->getData());
	Assert::same('text/plain', $response->getHeader('content-type'));
});


test('JSON error body under a non-JSON content type is decoded', function () {
	$headers = "HTTP/1.1 401 Unauthorized\r\nContent-Type: text/plain\r\n\r\n";
	$body = '{"error":{"message":"Incorrect API key provided"},"status":401}';
	CurlMocker::$response = $headers . $body;
	CurlMocker::$headerSize = strlen($headers);
	CurlMocker::$httpCode = 401;
	CurlMocker::$contentType = 'text/plain';

	$response = (new CurlClient)->fetch('https://api.example.com/data');

	Assert::same(401, $response->getStatusCode());
	Assert::same(['error' => ['message' => 'Incorrect API key provided'], 'status' => 401], $response->getData());
});


test('non-JSON error body stays a string', function () {
	$headers = "HTTP/1.1 502 Bad Gateway\r\nContent-Type: text/plain\r\n\r\n";
	$body = 'Bad gateway';
	CurlMocker::$response = $headers . $body;
	CurlMocker::$headerSize = strlen($headers);
	CurlMocker::$httpCode = 502;
	CurlMocker::$contentType = 'text/plain';

	$response = (new CurlClient)->fetch('https://api.example.com/data');

	Assert::same('Bad gateway', $response->getData());
});


test('successful body under a non-JSON content type stays a string even if it is JSON', function () {
	$headers = "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\n\r\n";
	$body = '{"status":"success"}';
	CurlMocker::$response = $headers . $body;
	CurlMocker::$headerSize = strlen($headers);
	CurlMocker::$httpCode = 200;
	CurlMocker::$contentType = 'text/plain';

	$response = (new CurlClient)->fetch('https://api.example.com/data');

	Assert::same('{"status":"success"}', $response->getData());
});


test('Network error handling', function () {
	CurlMocker::$response = false;
	CurlMocker::$errno = 6; // CURLE_COULDNT_RESOLVE_HOST
	CurlMocker::$error = 'Could not resolve host: api.example.com';

	$client = new CurlClient;

	Assert::exception(
		fn() => $client->fetch('https://api.example.com/data'),
		CommunicationException::class,
		'cURL request failed: [6] Could not resolve host: api.example.com',
	);
});


test('a failure before the request left says so', function () {
	CurlMocker::$response = false;
	CurlMocker::$errno = 7; // CURLE_COULDNT_CONNECT
	CurlMocker::$error = 'Failed to connect';

	Assert::exception(
		fn() => (new CurlClient)->fetch('https://api.example.com/data', ['q' => 1]),
		AIAccess\RequestNotSentException::class,
		'cURL request failed: [7] Failed to connect',
	);
});


test('a timeout after the request left is not reported as unsent', function () {
	CurlMocker::$response = false;
	CurlMocker::$errno = 28; // CURLE_OPERATION_TIMEDOUT
	CurlMocker::$error = 'Operation timed out';
	CurlMocker::$requestSize = 131;

	$e = Assert::exception(
		fn() => (new CurlClient)->fetch('https://api.example.com/data', ['q' => 1]),
		CommunicationException::class,
		'cURL request failed: [28] Operation timed out',
	);
	Assert::false($e instanceof AIAccess\RequestNotSentException);
});


test('Invalid JSON response handling', function () {
	$headers = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n";
	$body = '{invalid json:data}';
	CurlMocker::$response = $headers . $body;
	CurlMocker::$headerSize = strlen($headers);
	CurlMocker::$httpCode = 200;
	CurlMocker::$contentType = 'application/json';

	$client = new CurlClient;

	Assert::exception(
		fn() => $client->fetch('https://api.example.com/data'),
		CommunicationException::class,
		'Invalid JSON response from API: Syntax error%a?%',
	);
});

test('Custom options and proxy setting', function () {
	$headers = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n";
	$body = '{"status":"success"}';
	CurlMocker::$response = $headers . $body;
	CurlMocker::$headerSize = strlen($headers);
	CurlMocker::$httpCode = 200;

	$client = new CurlClient;
	$client->setOptions(
		connectTimeout: 5,
		requestTimeout: 30,
		proxy: 'http://proxy.example.com:8080',
	);

	$client->fetch('https://api.example.com/data');

	Assert::same(5, CurlMocker::$options[CURLOPT_CONNECTTIMEOUT]);
	Assert::same(30, CurlMocker::$options[CURLOPT_TIMEOUT]);
	Assert::same('http://proxy.example.com:8080', CurlMocker::$options[CURLOPT_PROXY]);
});


test('string payload is sent as the request body', function () {
	CurlMocker::reset();
	CurlMocker::$response = '{"ok":true}';
	CurlMocker::$contentType = 'application/json';

	$client = new CurlClient;
	$client->fetch('https://api.example.com/data', 'raw body');

	Assert::same('raw body', CurlMocker::$options[CURLOPT_POSTFIELDS]);
	Assert::same('POST', CurlMocker::$options[CURLOPT_CUSTOMREQUEST]);
});


test('streaming delivers body chunks and parses headers', function () {
	CurlMocker::$headerLines = ["HTTP/1.1 200 OK\r\n", "content-type: text/event-stream\r\n", "\r\n"];
	CurlMocker::$streamChunks = ["data: a\n", "\ndata: b\n\n"];

	$received = [];
	$response = (new CurlClient)->fetch(
		'https://api.example.com/stream',
		['q' => 1],
		onChunk: function (string $chunk) use (&$received) { $received[] = $chunk; },
	);

	Assert::same(["data: a\n", "\ndata: b\n\n"], $received);
	Assert::same(200, $response->getStatusCode());
	Assert::same('text/event-stream', $response->getHeader('content-type'));
	Assert::null($response->getData());
});


test('an error status is not a stream: the body is buffered whole', function () {
	CurlMocker::$httpCode = 429;
	CurlMocker::$headerLines = ["HTTP/1.1 429 Too Many Requests\r\n", "\r\n"];
	CurlMocker::$streamChunks = ['{"error":{"mess', 'age":"slow down"}}'];

	$called = 0;
	$response = (new CurlClient)->fetch(
		'https://api.example.com/stream',
		['q' => 1],
		onChunk: function () use (&$called) { $called++; },
	);

	Assert::same(0, $called);
	Assert::same(429, $response->getStatusCode());
	Assert::same(['error' => ['message' => 'slow down']], $response->getData());
});


test('a redirect body is not streamed either', function () {
	CurlMocker::$httpCode = 302;
	CurlMocker::$streamChunks = ['<html>moved</html>'];

	$called = 0;
	$response = (new CurlClient)->fetch(
		'https://api.example.com/stream',
		['q' => 1],
		onChunk: function () use (&$called) { $called++; },
	);

	Assert::same(0, $called);
	Assert::same(302, $response->getStatusCode());
});


test('the consumer stopping the stream is not a transport failure', function () {
	CurlMocker::$streamChunks = ['one', 'two', 'three'];

	$received = [];
	$response = (new CurlClient)->fetch(
		'https://api.example.com/stream',
		['q' => 1],
		onChunk: function (string $chunk) use (&$received) {
			$received[] = $chunk;
			return false;
		},
	);

	Assert::same(['one'], $received);
	Assert::same(200, $response->getStatusCode());
});


test('a mid-stream transport failure still throws', function () {
	CurlMocker::$response = false;
	CurlMocker::$errno = 18; // CURLE_PARTIAL_FILE
	CurlMocker::$error = 'transfer closed with outstanding read data remaining';
	CurlMocker::$requestSize = 131;

	$e = Assert::exception(
		fn() => (new CurlClient)->fetch('https://api.example.com/stream', ['q' => 1], onChunk: fn() => null),
		CommunicationException::class,
		'%a%transfer closed%a%',
	);
	Assert::false($e instanceof AIAccess\RequestNotSentException);
});


test('a broken JSON body does not hide the status of an error', function () {
	$headers = "HTTP/1.1 429 Too Many Requests\r\nContent-Type: application/json\r\nRetry-After: 5\r\n\r\n";
	CurlMocker::$response = $headers . '{"error":';
	CurlMocker::$headerSize = strlen($headers);
	CurlMocker::$httpCode = 429;
	CurlMocker::$contentType = 'application/json';

	$response = (new CurlClient)->fetch('https://api.example.com/data', ['q' => 1]);

	Assert::same(429, $response->getStatusCode());
	Assert::same('5', $response->getHeader('retry-after'));
	Assert::same('{"error":', $response->getData());
});


test('a consumer that throws ends the transfer', function () {
	CurlMocker::$streamChunks = ['one', 'two', 'three'];

	$received = [];
	$onChunk = function (string $chunk) use (&$received) {
		$received[] = $chunk;
		throw new RuntimeException('enough');
	};
	Assert::exception(
		fn() => (new CurlClient)->fetch('https://api.example.com/stream', ['q' => 1], onChunk: $onChunk),
		RuntimeException::class,
		'enough',
	);
	Assert::same(['one'], $received);
	Assert::same(1, CurlMocker::$options[CURLOPT_TIMEOUT_MS]); // the real cURL goes on until it is told to stop
});


test('a stream that is read normally keeps its timeouts', function () {
	CurlMocker::$streamChunks = ['one', 'two'];
	(new CurlClient)->fetch('https://api.example.com/stream', ['q' => 1], onChunk: fn() => null);

	Assert::same(0, CurlMocker::$options[CURLOPT_TIMEOUT]);
	Assert::hasNotKey(CURLOPT_TIMEOUT_MS, CurlMocker::$options);
});
