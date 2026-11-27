<?php
/**
 * ISBN checks and how the books source reads what's scanned or typed. No network.
 *
 *   php tests/isbn_test.php
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/Capture.php';
require dirname(__DIR__) . '/src/Isbn.php';
require dirname(__DIR__) . '/src/Sources/LookupSource.php';
require dirname(__DIR__) . '/src/Sources/BookSource.php';

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    if (!$ok) {
        $failures++;
    }
}

echo "Isbn\n";
check(Isbn::normalize('9780553380163') === '9780553380163', 'ISBN-13');
check(Isbn::normalize('978-0-553-38016-3') === '9780553380163', 'ISBN-13 with dashes');
check(Isbn::normalize('0553380168') === '9780553380163', 'ISBN-10 becomes ISBN-13');
check(Isbn::normalize('0-8044-2957-X') === '9780804429573' && Isbn::normalize('080442957x') === '9780804429573', 'ISBN-10 ending in X, either case');
check(Isbn::normalize('9780553380164') === null, 'wrong ISBN-13 check digit');
check(Isbn::normalize('0553380167') === null, 'wrong ISBN-10 check digit');
check(Isbn::normalize('5702017583488') === null, 'a valid barcode outside 978/979 is not an ISBN');
check(Isbn::normalize('') === null && Isbn::normalize('hello') === null, 'empty and text');
check(Isbn::isBookland('9791032305690') && !Isbn::isBookland('5702017583488'), '979 counts as a book');
check(Isbn::display('9780553380163') === '978-0553380163', 'display');

echo "BookSource::classify\n";
$src = (new ReflectionClass(BookSource::class))->newInstanceWithoutConstructor();
check($src->classify('9780553380163') === ['type' => 'identifier', 'key' => '9780553380163'], 'scanned book barcode is the ISBN');
check($src->classify(' 0-553-38016-8 ') === ['type' => 'identifier', 'key' => '9780553380163'], 'typed ISBN-10 with dashes and spaces');
check($src->classify('5702017583488') === ['type' => 'barcode', 'key' => '5702017583488'], 'another barcode is kept as a barcode');
check($src->classify('036000291452') === ['type' => 'barcode', 'key' => '0036000291452'], 'a 12-digit UPC is read as a barcode');
check($src->classify('12345') === null && $src->classify('9780553380164') === null, 'junk and bad check digits are refused');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
