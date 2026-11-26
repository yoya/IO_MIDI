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

// run php in a child process (for code that calls exit or writes to STDOUT/STDERR)
function runPHP($args, $stdin, $include_path = null, $cwd = null) {
    global $root;
    $cmd = array(PHP_BINARY, '-d', 'display_errors=stderr',
                 '-d', 'include_path='.(is_null($include_path) ? get_include_path() : $include_path));
    $cmd = implode(' ', array_map('escapeshellarg', array_merge($cmd, $args)));
    $proc = proc_open($cmd, array(array('pipe', 'r'), array('pipe', 'w'), array('pipe', 'w')), $pipes, is_null($cwd) ? $root : $cwd);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($proc);
    return array($status, $stdout, $stderr);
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

/*
 * unknown 0xF? status: parse and build throw an exception (no exit)
 */
try {
    parseMIDI(mthd(0, 1, 480).mtrk(vlq(0)."\xF1\x00".vlq(0)."\xFF\x2F\x00"));
    $e = null;
} catch (Exception $e) {
}
check('unknown status parse exception', true, $e instanceof Exception && strpos($e->getMessage(), "unknown status=0xF1") !== false);
$midi = parseMIDI(mthd(0, 1, 480).mtrk(vlq(0)."\xFF\x2F\x00"));
$midi->tracks[0]['track'][0]['EventType'] = 0x7;
try {
    $midi->build();
    $e = null;
} catch (Exception $e) {
}
check('unknown EventType build exception', true, $e instanceof Exception && strpos($e->getMessage(), "unknown EventType=0x07") !== false);
$tmpfile = tempnam(sys_get_temp_dir(), 'iomidi');
file_put_contents($tmpfile, mthd(0, 1, 480).mtrk(vlq(0)."\xF1\x00".vlq(0)."\xFF\x2F\x00"));
list($status, $stdout, $stderr) = runPHP(array('sample/mididump.php', '-f', $tmpfile), '');
unlink($tmpfile);
check('unknown status mididump exit status', 1, $status);
check('unknown status mididump message', true, strpos($stderr, "unknown status=0xF1") !== false);
check('unknown status no undefined variable', false, strpos($stdout.$stderr, "Undefined variable") !== false);

/*
 * MThd longer than 6 bytes: nothing on STDOUT (sample filters write MIDI there)
 */
list($status, $stdout, $stderr) = runPHP(array('-r', 'require "IO/MIDI.php"; $m = new IO_MIDI(); $m->parse(stream_get_contents(STDIN)); echo count($m->tracks);'),
                                         "MThd".pack('N', 8).pack('nnn', 0, 1, 480)."\0\0".mtrk(vlq(0)."\xFF\x2F\x00"));
check('long MThd stdout', '1', $stdout);
check('long MThd stderr', true, strpos($stderr, "done:14 next:16") !== false);

/*
 * sample/midiformat.php: a format 0 input is written once, unchanged
 */
$smf = mthd(0, 1, 480).mtrk(vlq(0)."\x90\x3C\x40".vlq(480)."\x80\x3C\x00".vlq(0)."\xFF\x2F\x00");
$tmpfile = tempnam(sys_get_temp_dir(), 'iomidi');
file_put_contents($tmpfile, $smf);
list($status, $stdout, $stderr) = runPHP(array('sample/midiformat.php', '-f', $tmpfile, '-v', '0'), '');
unlink($tmpfile);
check('midiformat format 0 unchanged', bin2hex($smf), bin2hex($stdout));

/*
 * sample/midiformat.php: format 1 -> 0 keeps every event, one End of Track at the end
 */
$eot = vlq(0)."\xFF\x2F\x00";
$tempo = "\xFF\x51\x03\x07\xA1\x20";
$smf = mthd(1, 3, 480)
     . mtrk(vlq(0).$tempo.$eot)
     . mtrk(vlq(0)."\x90\x3C\x40".vlq(0)."\x90\x40\x40".vlq(480)."\x80\x3C\x00".vlq(0)."\x80\x40\x00".$eot)
     . mtrk(vlq(0)."\x91\x43\x40".vlq(240)."\x81\x43\x00".vlq(720)."\xFF\x2F\x00");
$expect = mthd(0, 1, 480)
        . mtrk(vlq(0).$tempo.vlq(0)."\x90\x3C\x40".vlq(0)."\x90\x40\x40".vlq(0)."\x91\x43\x40"
               .vlq(240)."\x81\x43\x00".vlq(240)."\x80\x3C\x00".vlq(0)."\x80\x40\x00".vlq(480)."\xFF\x2F\x00");
$tmpfile = tempnam(sys_get_temp_dir(), 'iomidi');
file_put_contents($tmpfile, $smf);
list($status, $stdout, $stderr) = runPHP(array('sample/midiformat.php', '-f', $tmpfile, '-v', '0'), '');
unlink($tmpfile);
check('midiformat format 1 -> 0', bin2hex($expect), bin2hex($stdout));

/*
 * sample/midiformat.php: format 0 -> 1 (conductor track + one track per channel), and back
 */
$fmt1 = mthd(1, 3, 480)
      . mtrk(vlq(0).$tempo.vlq(0)."\xF0".vlq(3)."\x43\x10\xF7".vlq(960)."\xFF\x2F\x00")
      . mtrk(vlq(0)."\x90\x3C\x40".vlq(480)."\x80\x3C\x00".vlq(480)."\xFF\x2F\x00")
      . mtrk(vlq(240)."\x93\x43\x40".vlq(240)."\x83\x43\x00".vlq(480)."\xFF\x2F\x00");
$fmt0 = mthd(0, 1, 480)
      . mtrk(vlq(0).$tempo.vlq(0)."\xF0".vlq(3)."\x43\x10\xF7".vlq(0)."\x90\x3C\x40".vlq(240)."\x93\x43\x40"
             .vlq(240)."\x80\x3C\x00".vlq(0)."\x83\x43\x00".vlq(480)."\xFF\x2F\x00");
$tmpfile = tempnam(sys_get_temp_dir(), 'iomidi');
file_put_contents($tmpfile, $fmt1);
list($status, $stdout, $stderr) = runPHP(array('sample/midiformat.php', '-f', $tmpfile, '-v', '0'), '');
check('midiformat format 1 -> 0 (canonical)', bin2hex($fmt0), bin2hex($stdout));
file_put_contents($tmpfile, $stdout);
list($status, $stdout, $stderr) = runPHP(array('sample/midiformat.php', '-f', $tmpfile, '-v', '1'), '');
check('midiformat format 0 -> 1', bin2hex($fmt1), bin2hex($stdout));
check('midiformat format 0 -> 1: exit status', 0, $status);
file_put_contents($tmpfile, $fmt1);
list($status, $stdout, $stderr) = runPHP(array('sample/midiformat.php', '-f', $tmpfile, '-v', '1'), '');
check('midiformat format 1 -v 1 unchanged', bin2hex($fmt1), bin2hex($stdout));
unlink($tmpfile);

/*
 * sample/midiprogram.php, midiprogramzero.php: -p is the data byte (0 to 127)
 */
$prog = function ($p) { return mthd(0, 1, 480).mtrk(vlq(0)."\xC0".chr($p).vlq(0)."\x90\x3C\x40".vlq(0)."\xFF\x2F\x00"); };
$tmpfile = tempnam(sys_get_temp_dir(), 'iomidi');
file_put_contents($tmpfile, $prog(5));
foreach (array('midiprogram', 'midiprogramzero') as $tool) {
    foreach (array(0, 40, 127) as $p) {
        list($status, $stdout, $stderr) = runPHP(array("sample/$tool.php", '-f', $tmpfile, '-p', "$p"), '');
        check("$tool -p $p", bin2hex($prog($p)), bin2hex($stdout));
    }
    list($status, $stdout, $stderr) = runPHP(array("sample/$tool.php", '-f', $tmpfile), '');
    check("$tool without -p", bin2hex($prog(0)), bin2hex($stdout));
    foreach (array('128', '-1', 'x') as $p) {
        list($status, $stdout, $stderr) = runPHP(array("sample/$tool.php", '-f', $tmpfile, '-p', $p), '');
        check("$tool -p $p rejected", 1, $status);
    }
}
unlink($tmpfile);

/*
 * sample/midisysexadd.php -t: inserted at that time, other events keep their time
 */
$sx = "\xF0".vlq(3)."\x43\x00\xF7";
$tmpfile = tempnam(sys_get_temp_dir(), 'iomidi');
file_put_contents($tmpfile, mthd(0, 1, 480).mtrk(vlq(0)."\xC0\x00".vlq(100)."\x90\x3C\x40".vlq(800)."\xFF\x2F\x00"));
foreach (array(
             50 => vlq(0)."\xC0\x00".vlq(50).$sx.vlq(50)."\x90\x3C\x40".vlq(800)."\xFF\x2F\x00",
             900 => vlq(0)."\xC0\x00".vlq(100)."\x90\x3C\x40".vlq(800).$sx.vlq(0)."\xFF\x2F\x00",
             1000 => vlq(0)."\xC0\x00".vlq(100)."\x90\x3C\x40".vlq(900).$sx.vlq(0)."\xFF\x2F\x00",
         ) as $t => $body) {
    list($status, $stdout, $stderr) = runPHP(array('sample/midisysexadd.php', '-f', $tmpfile, '-s', '4300F7', '-t', "$t"), '');
    check("midisysexadd -t $t", bin2hex(mthd(0, 1, 480).mtrk($body)), bin2hex($stdout));
    check("midisysexadd -t $t warnings", '', $stderr);
}
unlink($tmpfile);

/*
 * sample/midiinfo.php: a channel without Note On
 */
$tmpfile = tempnam(sys_get_temp_dir(), 'iomidi');
file_put_contents($tmpfile, mthd(0, 1, 480).mtrk(vlq(0)."\xB0\x07\x64".vlq(0)."\xFF\x2F\x00"));
list($status, $stdout, $stderr) = runPHP(array('sample/midiinfo.php', '-f', $tmpfile), '');
unlink($tmpfile);
check('midiinfo no note on: exit status', 0, $status);
check('midiinfo no note on: KeyRange', true, strpos($stdout, "KeyRange: (none)") !== false);

/*
 * putVaribleLengthValue: zero given as string or float
 */
$warnings = 0;
set_error_handler(function () use (&$warnings) { $warnings++; return true; });
foreach (array(0, "0", 0.0, 127, 128, "300", 0x0FFFFFFF) as $v) {
    $writer = new IO_Bit();
    $midi = new IO_MIDI();
    $midi->putVaribleLengthValue($writer, $v);
    check('putVaribleLengthValue '.var_export($v, true), bin2hex(vlq((int)$v)), bin2hex($writer->output()));
}
restore_error_handler();
check('putVaribleLengthValue warnings', 0, $warnings);

/*
 * unknown chunks are skipped while parsing and written back by build
 */
$trk1 = mtrk(vlq(0)."\x90\x3C\x40".vlq(0)."\xFF\x2F\x00");
$trk2 = mtrk(vlq(0)."\x91\x3E\x40".vlq(0)."\xFF\x2F\x00");
$smf = mthd(1, 2, 480)."XXXX".pack('N', 5)."abcde".$trk1."YYYY".pack('N', 0).$trk2."ZZZZ".pack('N', 3)."xyz";
list($status, $stdout, $stderr) = runPHP(array('-r', 'require "IO/MIDI.php"; $m = new IO_MIDI(); $m->parse(stream_get_contents(STDIN)); echo count($m->tracks).",".count($m->unknown_chunks).",".bin2hex($m->build());'), $smf);
check('unknown chunk: tracks, chunks, build', '2,3,'.bin2hex($smf), $stdout);
check('unknown chunk: warning', true, strpos($stderr, "Unknown chunk (type=XXXX) skipped") !== false);
list($status, $stdout, $stderr) = runPHP(array('-r', 'require "IO/MIDI.php"; $m = new IO_MIDI(); $m->parse(stream_get_contents(STDIN)); echo count($m->tracks).",".count($m->unknown_chunks);'),
                                         mthd(1, 2, 480).$trk1."XXXX".pack('N', 100)."abc");
check('truncated unknown chunk: stops there', '1,0', $stdout);
check('truncated unknown chunk: exit status', 0, $status);

/*
 * NSX-39 SysEx: type table and command table agree with the NSX-39 MIDI guide
 */
require_once 'IO/MIDI/SysEx/NSX39.php';
$warnings = 0;
set_error_handler(function () use (&$warnings) { $warnings++; return true; });
$nsx = new IO_MIDI_SysEx_NSX39();
ob_start();
$nsx->dumpPayload("\x11\x05\x01\x02\x7F");
$nsx->dumpPayload("\x02\x05");
$nsx->dumpPayload("\x30");
$out = ob_get_clean();
restore_error_handler();
check('NSX39 VERSION_RESPONSE', true, strpos($out, "VERSION_RESPONSE(17), VERSION:05 01 02 7F") !== false);
check('NSX39 type 0x02 not VERSION_RESPONSE', true, strpos($out, "UNKNOWN(2), Not implemented") !== false);
check('NSX39 unknown type warnings', 0, $warnings);
check('NSX39 SLOT_EXE first', 'SLOT_EXE', $nsx->getCommandName("\x0a\x48\x00\x00"));
check('NSX39 SLOT_EXE last', 'SLOT_EXE', $nsx->getCommandName("\x0a\x48\x00\x7f"));
check('NSX39 after SLOT_EXE', 'Unknown', $nsx->getCommandName("\x0a\x48\x01\x00"));

/*
 * own files are loaded relative to IO/MIDI.php (repo not on include_path, as with Composer)
 */
$ip = array();
foreach (explode(PATH_SEPARATOR, get_include_path()) as $dir) {
    if ($dir !== '' && realpath($dir) !== realpath($root) && realpath($dir) !== realpath('.')) {
        $ip[] = $dir;
    }
}
$ip = implode(PATH_SEPARATOR, $ip);
$cwd = sys_get_temp_dir();
$nsx39 = mthd(0, 1, 480).mtrk(vlq(0)."\xF0".vlq(6)."\x43\x79\x09\x11\x01\xF7".vlq(0)."\xFF\x2F\x00");
list($status, $stdout, $stderr) = runPHP(array('-r', 'require $argv[1]; $m = new IO_MIDI(); $m->parse(stream_get_contents(STDIN)); $m->dump();', $root.'/IO/MIDI.php'),
                                         $nsx39, $ip, $cwd);
check('load without include_path: exit status', 0, $status);
check('load without include_path: SysEx vendor', true, strpos($stdout, "VERSION_REQUEST") !== false);
$tmpfile = tempnam(sys_get_temp_dir(), 'iomidi');
file_put_contents($tmpfile, $nsx39);
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/mididump.php', '-f', $tmpfile), '', $ip, $cwd);
check('sample without include_path: exit status', 0, $status);
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/midiinfo.php', '-f', $tmpfile), '', $ip, $cwd);
unlink($tmpfile);
check('midiinfo without include_path: exit status', 0, $status);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
