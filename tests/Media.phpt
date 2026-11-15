<?php declare(strict_types=1);

use AIAccess\Media;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


test('fromFile detects the mime type', function () {
	$file = getTempDir() . '/pixel.gif';
	file_put_contents($file, base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', strict: true));

	$media = Media::fromFile($file);

	Assert::same('image/gif', $media->getMimeType());
	Assert::same(file_get_contents($file), $media->getData());
});


test('fromFile reports a missing file', function () {
	Assert::exception(
		fn() => Media::fromFile(getTempDir() . '/nope.png'),
		AIAccess\IOException::class,
	);
});


test('save writes the file', function () {
	$file = getTempDir() . '/image.png';
	(new Media('binary', 'image/png'))->save($file);

	Assert::same('binary', file_get_contents($file));
});


test('save reports an unwritable path', function () {
	Assert::exception(
		fn() => (new Media('x', 'image/png'))->save(getTempDir() . '/nope/deep/image.png'),
		AIAccess\IOException::class,
	);
});


test('the generated file name takes the extension only where the subtype is one', function () {
	$cases = [
		'application/pdf' => 'file.pdf',
		'image/png' => 'file.png',
		'image/svg+xml' => 'file.svg',
		// a structured subtype hides no extension in its first word
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'file.bin',
		'application/octet-stream' => 'file.bin',
	];

	foreach ($cases as $mime => $expected) {
		Assert::same($expected, (new Media('x', $mime))->getFileName(), $mime);
	}

	// a name given by the caller wins over anything derived
	Assert::same('report.docx', (new Media('x', 'application/pdf', fileName: 'report.docx'))->getFileName());
});
