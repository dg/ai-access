<?php declare(strict_types=1);

use AIAccess\Http\FormData;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('FormData addFile with auto-detected filename', function () {
	$tempFile = getTempDir() . '/formdata-test.txt';
	file_put_contents($tempFile, 'test content');

	$form = new FormData;
	$form->addFile('file', $tempFile);

	$items = $form->getItems();
	Assert::count(1, $items);
	Assert::same(
		['path' => $tempFile, 'name' => 'formdata-test.txt', 'mime' => null],
		$items['file'],
	);

	unlink($tempFile);
});


test('FormData invalid file path', function () {
	$form = new FormData;

	Assert::exception(
		fn() => $form->addFile('file', '/non/existent/path.txt'),
		AIAccess\LogicException::class,
		'File not found or not readable: /non/existent/path.txt',
	);
});
