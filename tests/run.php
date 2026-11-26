<?php
/*
 * regression tests (no dependency)
 * usage: php tests/run.php
 *   IO_Bit is loaded from vendor/ (composer install) or include_path.
 */

$root = dirname(dirname(__FILE__));
if (is_readable($root.'/vendor/autoload.php')) {
    require_once $root.'/vendor/autoload.php';
}
set_include_path($root.PATH_SEPARATOR.get_include_path());
require_once 'IO/MIDI.php';

$failed = 0;
$passed = 0;

function check($name, $expect, $actual) {
    global $failed, $passed;
    if ($expect === $actual) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL: $name".PHP_EOL;
    echo "  expect: ".var_export($expect, true).PHP_EOL;
    echo "  actual: ".var_export($actual, true).PHP_EOL;
}

function vlq($v) {
    $b = chr($v & 0x7f);
    for ($v >>= 7; $v > 0; $v >>= 7) {
        $b = chr(0x80 | ($v & 0x7f)).$b;
    }
    return $b;
}

function mthd($format, $ntracks, $division) {
    return "MThd".pack('N', 6).pack('nnn', $format, $ntracks, $division);
}

function mtrk($body) {
    return "MTrk".pack('N', strlen($body)).$body;
}

function parseMIDI($data) {
    $midi = new IO_MIDI();
    $midi->parse($data);
    return $midi;
}

/*
 * parse -> build roundtrip (the library must load on PHP 8)
 */
$body = vlq(0)."\xB0\x07\x64"        // CC7 (Value)
      . vlq(0)."\xB0\x00\x01"        // CC0 (LSB)
      . vlq(0)."\xB0\x65\x00"        // CC101 (MSB)
      . vlq(0)."\xC0\x05"            // program change
      . vlq(10)."\x90\x3C\x40"       // note on
      . vlq(200)."\xE0\x00\x40"      // pitch bend
      . vlq(0)."\xF0".vlq(3)."\x43\x10\xF7"     // SysEx
      . vlq(0)."\xFF\x58\x04\x04\x02\x18\x08"   // time signature
      . vlq(0)."\xFF\x2F\x00";       // end of track
$smf = mthd(0, 1, 480).mtrk($body);
$midi = parseMIDI($smf);
$track = $midi->tracks[0]['track'];
check('CC7 Value', 0x64, $track[0]['Value']);
check('CC0 LSB', 1, $track[1]['LSB']);
check('CC101 MSB', 0, $track[2]['MSB']);
check('roundtrip', bin2hex($smf), bin2hex($midi->build()));
ob_start();
$midi->dump();
$dump = ob_get_clean();
check('dump time signature', true, strpos($dump, "MetaEventData:4/4(04021808)") !== false);

/*
 * running status data byte with no previous status: exception, not a hang
 */
set_time_limit(5);
try {
    parseMIDI(mthd(0, 1, 480).mtrk(vlq(0)."\x3C\x40".vlq(0)."\xFF\x2F\x00"));
    $e = null;
} catch (Exception $e) {
}
check('running status without previous status', true, $e instanceof Exception);
set_time_limit(0);

/*
 * running status after a status byte still works
 */
$track = parseMIDI(mthd(0, 1, 480).mtrk(vlq(0)."\x90\x3C\x40".vlq(0)."\x3E\x41".vlq(0)."\xFF\x2F\x00"))->tracks[0]['track'];
check('running status note on', array(9, 0x3E, 0x41), array($track[1]['EventType'], $track[1]['NoteNumber'], $track[1]['Velocity']));

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
