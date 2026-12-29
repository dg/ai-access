<?php declare(strict_types=1);

// dresscode:disable hygiene.defaultArgument -- the named arguments say what the call does

use AIAccess\CommunicationException;
use AIAccess\Http\{CachingClient, ObservableClient, Response, RetryClient};
use Tester\Assert;
use Tests\Support\FakeHttpClient;

require __DIR__ . '/../bootstrap.php';


/** Stands in for the gadget a tampered cache file would try to build. */
class CacheGadget
{
	public static bool $woken = false;


	public function __unserialize(array $data): void
	{
		self::$woken = true;
	}
}


/**
 * Deliberately not getTempDir(): that directory has a garbage collector any test
 * process can trigger, and a cache purged mid-run is indistinguishable from a miss.
 */
function cacheDir(string $name): string
{
	static $dir = null;
	if ($dir === null) {
		$dir = sys_get_temp_dir() . '/aiaccess-http-cache-' . getmypid();
		Tester\Helpers::purge($dir);
	}
	return $dir . '/' . $name;
}


/** Throws the exception on the first call and answers on the next one. */
function failingOnce(Throwable $failure): FakeHttpClient
{
	return new class ($failure) extends FakeHttpClient {
		public int $calls = 0;


		public function __construct(
			private Throwable $failure,
		) {
		}


		public function fetch(
			string $url,
			string|array|AIAccess\Http\FormData|null $payload = null,
			array $headers = [],
			?string $method = null,
			?Closure $onChunk = null,
		): Response
		{
			return ++$this->calls === 1 ? throw $this->failure : new Response(200, [], ['ok' => true]);
		}
	};
}


test('retries a rate limit and returns the successful response', function () {
	$slept = [];
	$http = (new FakeHttpClient)
		->queue(['error' => 'slow down'], 429)
		->queue(['ok' => true]);

	$client = new RetryClient($http, sleep: function ($s) use (&$slept) { $slept[] = $s; });
	$response = $client->fetch('https://api.example.com/x', ['a' => 1]);

	Assert::same(['ok' => true], $response->getData());
	Assert::count(2, $http->requests);
	Assert::count(1, $slept);
});


test('honours retry-after', function () {
	$slept = [];
	$http = (new FakeHttpClient)
		->queue([], 429, ['retry-after' => ['7']])
		->queue(['ok' => true]);

	(new RetryClient($http, sleep: function ($s) use (&$slept) { $slept[] = $s; }))
		->fetch('https://api.example.com/x');

	Assert::same([7.0], $slept);
});


test('gives up after maxAttempts and returns the last response', function () {
	$http = (new FakeHttpClient)->queue([], 500)->queue([], 500)->queue([], 500);

	$response = (new RetryClient($http, maxAttempts: 3, sleep: fn() => null))
		->fetch('https://api.example.com/x');

	Assert::same(500, $response->getStatusCode());
	Assert::count(3, $http->requests);
});


test('does not retry a client error', function () {
	$http = (new FakeHttpClient)->queue([], 400);

	$response = (new RetryClient($http, sleep: fn() => null))->fetch('https://api.example.com/x');

	Assert::same(400, $response->getStatusCode());
	Assert::count(1, $http->requests);
});


test('a GET is repeated even after it left, reading costs nothing', function () {
	$http = failingOnce(new CommunicationException('connection reset'));

	$response = (new RetryClient($http, sleep: fn() => null))->fetch('https://api.example.com/x');

	Assert::same(['ok' => true], $response->getData());
	Assert::same(2, $http->calls);
});


test('a generation that never left is repeated', function () {
	$http = failingOnce(new AIAccess\RequestNotSentException('connection refused'));

	$response = (new RetryClient($http, sleep: fn() => null))->fetch('https://api.example.com/x', ['q' => 1]);

	Assert::same(['ok' => true], $response->getData());
	Assert::same(2, $http->calls);
});


test('a generation that may have reached the server is not paid for twice', function () {
	$http = failingOnce(new CommunicationException('Operation timed out'));

	Assert::exception(
		fn() => (new RetryClient($http, sleep: fn() => null))->fetch('https://api.example.com/x', ['q' => 1]),
		CommunicationException::class,
		'Operation timed out',
	);
	Assert::same(1, $http->calls);
});


test('a generation is repeated only after a status saying the server did not work on it', function () {
	foreach ([408 => 2, 429 => 2, 500 => 2, 503 => 2, 502 => 1, 504 => 1, 520 => 1] as $status => $calls) {
		$http = (new FakeHttpClient)->queue([], $status)->queue(['ok' => true]);
		(new RetryClient($http, sleep: fn() => null))->fetch('https://api.example.com/x', ['q' => 1]);
		Assert::count($calls, $http->requests, "status $status");
	}
});


test('a GET is repeated after a gateway gave up, whatever the case of the method', function () {
	foreach ([[502, null], [504, 'get']] as [$status, $method]) {
		$http = (new FakeHttpClient)->queue([], $status)->queue(['ok' => true]);
		$response = (new RetryClient($http, sleep: fn() => null))->fetch('https://api.example.com/x', method: $method);
		Assert::same(['ok' => true], $response->getData());
	}
});


test('an explicit POST without a body is not repeated after it left either', function () {
	$http = failingOnce(new CommunicationException('Operation timed out'));

	Assert::exception(
		fn() => (new RetryClient($http, sleep: fn() => null))->fetch('https://api.example.com/x', method: 'POST'),
		CommunicationException::class,
	);
	Assert::same(1, $http->calls);
});


test('observes requests without leaking headers', function () {
	$seen = [];
	$http = (new FakeHttpClient)->queue(['ok' => true]);

	$client = new ObservableClient(
		$http,
		onRequest: function ($url, $payload) use (&$seen) {
			$seen['url'] = $url;
			$seen['payload'] = $payload;
		},
		onResponse: function (Response $r, float $elapsed) use (&$seen) {
			$seen['status'] = $r->getStatusCode();
			$seen['elapsed'] = $elapsed;
		},
	);
	$client->fetch('https://api.example.com/x', ['a' => 1], ['Authorization' => 'Bearer secret']);

	Assert::same('https://api.example.com/x', $seen['url']);
	Assert::same(['a' => 1], $seen['payload']);
	Assert::same(200, $seen['status']);
	Assert::true($seen['elapsed'] >= 0);
});


test('a request that never answered is reported as well', function () {
	$seen = [];
	$http = new class extends FakeHttpClient {
		public function fetch(
			string $url,
			string|array|AIAccess\Http\FormData|null $payload = null,
			array $headers = [],
			?string $method = null,
			?Closure $onChunk = null,
		): Response
		{
			throw new CommunicationException('Connection timed out');
		}
	};

	$client = new ObservableClient(
		$http,
		onRequest: function () use (&$seen) {
			$seen['request'] = true;
		},
		onResponse: function () use (&$seen) {
			$seen['response'] = true;
		},
		onError: function (Throwable $e, float $elapsed) use (&$seen) {
			$seen['error'] = $e->getMessage();
			$seen['elapsed'] = $elapsed;
		},
	);

	// the timeout is what a log is wanted for most, and it still travels on to the caller
	Assert::exception(
		fn() => $client->fetch('https://api.example.com/x'),
		CommunicationException::class,
		'Connection timed out',
	);
	Assert::same('Connection timed out', $seen['error']);
	Assert::true($seen['elapsed'] >= 0);
	Assert::true($seen['request']);
	Assert::false(isset($seen['response']));
});


test('a stream that dies halfway is reported the same way', function () {
	$delivered = $seen = [];
	$http = new class extends FakeHttpClient {
		public function fetch(
			string $url,
			string|array|AIAccess\Http\FormData|null $payload = null,
			array $headers = [],
			?string $method = null,
			?Closure $onChunk = null,
		): Response
		{
			$onChunk('half an answer');
			throw new CommunicationException('Connection reset by peer');
		}
	};

	$client = new ObservableClient($http, onError: function (Throwable $e) use (&$seen) {
		$seen[] = $e->getMessage();
	});

	$onChunk = function ($chunk) use (&$delivered) {
		$delivered[] = $chunk;
	};
	Assert::exception(
		fn() => $client->fetch('https://api.example.com/x', null, [], null, $onChunk),
		CommunicationException::class,
	);
	Assert::same(['half an answer'], $delivered);
	Assert::same(['Connection reset by peer'], $seen);
});


test('serves an identical request from the cache', function () {
	$http = (new FakeHttpClient)->queue(['answer' => 42]);
	$client = new CachingClient($http, cacheDir('http-cache'));

	$first = $client->fetch('https://api.example.com/x', ['q' => 'a']);
	$second = $client->fetch('https://api.example.com/x', ['q' => 'a']);

	Assert::same(['answer' => 42], $first->getData());
	Assert::same(['answer' => 42], $second->getData());
	Assert::count(1, $http->requests); // the second call never reached the network
});


test('a different payload is a different entry, and errors are not cached', function () {
	$http = (new FakeHttpClient)->queue(['a' => 1])->queue(['b' => 2])->queue([], 500)->queue(['c' => 3]);
	$client = new CachingClient($http, cacheDir('http-cache2'));

	Assert::same(['a' => 1], $client->fetch('https://x', ['q' => 'a'])->getData());
	Assert::same(['b' => 2], $client->fetch('https://x', ['q' => 'b'])->getData());
	Assert::same(500, $client->fetch('https://x', ['q' => 'c'])->getStatusCode());
	Assert::same(['c' => 3], $client->fetch('https://x', ['q' => 'c'])->getData());
});


test('a negative retry-after from a confused proxy is clamped, not slept', function () {
	$slept = [];
	$http = (new FakeHttpClient)
		->queue([], 429, ['retry-after' => ['-5']])
		->queue(['ok' => true]);

	(new RetryClient($http, sleep: function ($s) use (&$slept) { $slept[] = $s; }))
		->fetch('https://api.example.com/x');

	Assert::same([0.0], $slept);
});


test('501 is the server saying never, so it is not retried', function () {
	$http = (new FakeHttpClient)->queue([], 501);

	$response = (new RetryClient($http, sleep: fn() => null))->fetch('https://api.example.com/x');

	Assert::same(501, $response->getStatusCode());
	Assert::count(1, $http->requests);
});


test('the cache key tells apart requests differing only in a beta header', function () {
	$http = (new FakeHttpClient)
		->queue(['answer' => 'plain'])
		->queue(['answer' => 'beta']);
	$client = new CachingClient($http, cacheDir('cache-headers'));

	$plain = $client->fetch('https://api.example.com/x', ['q' => 1], ['x-api-key' => 'secret']);
	$beta = $client->fetch('https://api.example.com/x', ['q' => 1], ['x-api-key' => 'secret', 'anthropic-beta' => 'files-api']);
	$plainAgain = $client->fetch('https://api.example.com/x', ['q' => 1], ['x-api-key' => 'other']);

	Assert::same(['answer' => 'plain'], $plain->getData());
	Assert::same(['answer' => 'beta'], $beta->getData());
	// the API key stays out of the key, so this one is a cache hit
	Assert::same(['answer' => 'plain'], $plainAgain->getData());
	Assert::count(2, $http->requests);
});


test('a tampered cache file is a miss, and nothing it names gets built', function () {
	$dir = cacheDir('cache-tampered');
	$http = (new FakeHttpClient)->queue(['answer' => 'first'])->queue(['answer' => 'second']);
	$client = new CachingClient($http, $dir);

	$client->fetch('https://api.example.com/x', ['q' => 1]);
	$files = glob($dir . '/*.cache');
	Assert::count(1, $files);

	// a class named by the file must not be constructed, or a gadget chain starts here
	file_put_contents($files[0], serialize(new CacheGadget));
	$response = $client->fetch('https://api.example.com/x', ['q' => 1]);

	Assert::false(CacheGadget::$woken);
	Assert::same(['answer' => 'second'], $response->getData());
	Assert::count(2, $http->requests);
});


test('what belongs to the account and changes in time is never replayed', function () {
	$http = (new FakeHttpClient)
		->queue(['data' => [['id' => 'only-A', 'status' => 'in_progress']]])
		->queue(['data' => [['id' => 'only-B', 'status' => 'in_progress']]])
		->queue(['id' => 'only-B', 'status' => 'in_progress'])
		->queue(['id' => 'only-B', 'status' => 'completed']);
	$cache = new CachingClient($http, cacheDir('cache-accounts'));
	$a = new AIAccess\Provider\OpenAI\Client('A', $cache);
	$b = new AIAccess\Provider\OpenAI\Client('B', $cache);

	Assert::same('only-A', $a->listBatches()->current()->getId());
	Assert::same('only-B', $b->listBatches()->current()->getId());
	Assert::same(AIAccess\Batch\Status::InProgress, $b->retrieveBatch('only-B')->getStatus());
	Assert::same(AIAccess\Batch\Status::Completed, $b->retrieveBatch('only-B')->getStatus());
	Assert::count(4, $http->requests);
	Assert::same([], glob(cacheDir('cache-accounts') . '/*.cache'));
});


test('an answer of a model is replayed whoever asks again', function () {
	$http = (new FakeHttpClient)->queue(fixture('openai/chat'));
	$cache = new CachingClient($http, cacheDir('cache-answers'));
	foreach (['A', 'B'] as $key) {
		Assert::same(
			fixture('openai/chat')['output'][0]['content'][0]['text'],
			(new AIAccess\Provider\OpenAI\Client($key, $cache))->createChat('m')->sendMessage('Hi')->getText(),
		);
	}
	Assert::count(1, $http->requests);
});


test('a script run again pays for nothing, whatever it creates and deletes on the way', function () {
	$http = (new FakeHttpClient)
		->queue(['name' => 'cachedContents/one'])
		->queue(['candidates' => [['content' => ['parts' => [['text' => 'answer']]], 'finishReason' => 'STOP']]])
		->queue([])
		->queue(['name' => 'batches/one']);
	for ($i = 0; $i < 2; $i++) {
		$client = new AIAccess\Provider\Gemini\Client('key', new CachingClient($http, cacheDir('cache-gemini')));
		$name = $client->createCachedContent('long text', model: 'm');
		Assert::same('answer', $client->createChat('m')->setCachedContent($name)->sendMessage('Hi')->getText());
		$client->deleteCachedContent($name);
		$batch = $client->createBatch();
		$batch->addChat('a', 'm')->addMessage('Hi', AIAccess\Chat\Role::User);
		Assert::same('batches/one', $batch->submit()->getId());
	}
	Assert::count(4, $http->requests);
});
