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
 * meta events and SysEx don't become the running status: a data byte after
 * them is read with the last channel status, not as a meta event
 */
$track = parseMIDI(mthd(0, 1, 480).mtrk(vlq(0)."\x91\x3C\x40".vlq(0)."\xFF\x01\x01A".vlq(0)."\x3E\x41"
                                        .vlq(0)."\xF0".vlq(2)."\x7E\xF7".vlq(0)."\x40\x42".vlq(0)."\xFF\x2F\x00"))->tracks[0]['track'];
check('running status after meta event', array(9, 2, 0x3E, 0x41), array($track[2]['EventType'], $track[2]['MIDIChannel'], $track[2]['NoteNumber'], $track[2]['Velocity']));
check('running status after SysEx', array(9, 2, 0x40, 0x42), array($track[4]['EventType'], $track[4]['MIDIChannel'], $track[4]['NoteNumber'], $track[4]['Velocity']));
check('running status after meta event: event count', 6, count($track));
try {
    parseMIDI(mthd(0, 1, 480).mtrk(vlq(0)."\xFF\x01\x01A".vlq(0)."\x3C\x40".vlq(0)."\xFF\x2F\x00"));
    $e = null;
} catch (Exception $e) {
}
check('running status after meta event only', true, $e instanceof Exception && strpos($e->getMessage(), "running status without previous status") !== false);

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
 * sample/midiinfo.php: Note On with velocity 0 is counted as Note Off
 */
$tmpfile = tempnam(sys_get_temp_dir(), 'iomidi');
file_put_contents($tmpfile, mthd(0, 1, 480).mtrk(vlq(0)."\x90\x3C\x40".vlq(0)."\x3E\x40".vlq(480)."\x3C\x00".vlq(0)."\x80\x3E\x00".vlq(0)."\xFF\x2F\x00"));
list($status, $stdout, $stderr) = runPHP(array('sample/midiinfo.php', '-f', $tmpfile), '');
unlink($tmpfile);
check('midiinfo velocity 0: counts', true, strpos($stdout, "NoteOn/OffCount: 2  KeyRange: 60 <-> 62") !== false);

/*
 * no MThd: dump and midiinfo print the tracks without warnings, build throws
 */
$tmpfile = tempnam(sys_get_temp_dir(), 'iomidi');
file_put_contents($tmpfile, mtrk(vlq(0)."\x90\x3C\x40".vlq(0)."\xFF\x2F\x00"));
list($status, $stdout, $stderr) = runPHP(array('sample/mididump.php', '-f', $tmpfile, '-h', '-m'), '');
check('no MThd mididump: exit status', 0, $status);
check('no MThd mididump: warnings', '', $stderr);
check('no MThd mididump: track', true, strpos($stdout, "TRACK[0]:") !== false && strpos($stdout, "NoteNumber:60") !== false);
list($status, $stdout, $stderr) = runPHP(array('sample/midiinfo.php', '-f', $tmpfile), '');
check('no MThd midiinfo: exit status', 0, $status);
check('no MThd midiinfo: warnings', '', $stderr);
check('no MThd midiinfo: header', true, strpos($stdout, "Header: (none)") !== false);
list($status, $stdout, $stderr) = runPHP(array('sample/midiecho.php', '-f', $tmpfile), '');
check('no MThd midiecho: exit status', 1, $status);
check('no MThd midiecho: message only', "no MThd header\n", $stderr);
unlink($tmpfile);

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

/*
 * test data (tests/data/make.php): parse with values from the SMF spec
 */
$datadir = $root.'/tests/data';
function readData($name) {
    global $datadir;
    return file_get_contents("$datadir/$name");
}
// parse in a child process (unknown chunk warnings go to STDERR), returns the object
function parseChild($name) {
    global $datadir;
    list($status, $stdout, $stderr) = runPHP(array('-r', 'require "IO/MIDI.php"; $m = new IO_MIDI(); $m->parse(file_get_contents($argv[1])); echo serialize($m);', "$datadir/$name"), '');
    return array($status, unserialize($stdout), $stderr);
}
// parse in a child process, from a string
function parseQuiet($data) {
    list($status, $stdout, $stderr) = runPHP(array('-r', 'require "IO/MIDI.php"; $m = new IO_MIDI(); $m->parse(stream_get_contents(STDIN)); echo serialize($m);'), $data);
    return unserialize($stdout);
}
// event fields without the offset/length/time bookkeeping
function eventFields($track) {
    $ret = array();
    foreach ($track as $event) {
        foreach (array_keys($event) as $key) {
            if ($key[0] === '_') {
                unset($event[$key]);
            }
        }
        $ret[] = $event;
    }
    return $ret;
}
function trackOf($midi, $n) {
    return $midi->tracks[$n]['track'];
}

// format0.mid
$data = readData('format0.mid');
$midi = parseMIDI($data);
check('format0 header', array('Format' => 0, 'NumberOfTracks' => 1, 'DivisionFlag' => 0, 'Division' => 480), $midi->header['header']);
check('format0 header chunk length', 6, $midi->header['length']);
check('format0 track count', 1, count($midi->tracks));
check('format0 unknown chunks', 0, count($midi->unknown_chunks));
$track = trackOf($midi, 0);
check('format0 event count', 33, count($track));
check('format0 track name', array(0x03, 'format0'), array($track[0]['MetaEventType'], $track[0]['MetaEventData']));
check('format0 long text (2 byte length)', 200, strlen($track[1]['MetaEventData']));
check('format0 long text _length', 1 + 1 + 1 + 2 + 200, $track[1]['_length']);
check('format0 tempo', "\x07\xA1\x20", $track[2]['MetaEventData']);
check('format0 time signature', array(0x58, "\x03\x03\x18\x08"), array($track[3]['MetaEventType'], $track[3]['MetaEventData']));
check('format0 key signature', array(0x59, "\xFF\x00"), array($track[4]['MetaEventType'], $track[4]['MetaEventData']));
check('format0 unknown meta type', array(0x21, "\x00"), array($track[5]['MetaEventType'], $track[5]['MetaEventData']));
check('format0 meta has no channel', false, isset($track[0]['MIDIChannel']));
check('format0 SysEx', array(15, "\x7E\x7F\x09\x01\xF7"), array($track[6]['EventType'], $track[6]['SystemEx']));
check('format0 SysEx first part', "\x43\x10\x4C", $track[7]['SystemEx']);
check('format0 SysEx continued', array(15, "\x00\xF7"), array($track[8]['EventType'], $track[8]['SystemExCont']));
check('format0 CC0 LSB', array(11, 1, 0, 0), array($track[9]['EventType'], $track[9]['MIDIChannel'], $track[9]['ControllerType'], $track[9]['LSB']));
check('format0 running CC32', array(11, 32, 0), array($track[10]['EventType'], $track[10]['ControllerType'], $track[10]['Value']));
check('format0 program change (1 origin)', array(12, 1, 6), array($track[11]['EventType'], $track[11]['MIDIChannel'], $track[11]['ProgramNumber']));
check('format0 CC7', array(7, 100), array($track[12]['ControllerType'], $track[12]['Value']));
check('format0 running CC10', array(11, 10, 64), array($track[13]['EventType'], $track[13]['ControllerType'], $track[13]['Value']));
check('format0 running CC101 MSB', array(101, 0), array($track[14]['ControllerType'], $track[14]['MSB']));
check('format0 running CC100 LSB', array(100, 0), array($track[15]['ControllerType'], $track[15]['LSB']));
check('format0 running CC6 Value', array(6, 12), array($track[16]['ControllerType'], $track[16]['Value']));
check('format0 running CC99 MSB', array(99, 1), array($track[17]['ControllerType'], $track[17]['MSB']));
check('format0 running CC98 LSB', array(98, 2), array($track[18]['ControllerType'], $track[18]['LSB']));
check('format0 running CC1 LSB', array(1, 16), array($track[19]['ControllerType'], $track[19]['LSB']));
check('format0 note on', array(9, 1, 60, 100, 0), array($track[20]['EventType'], $track[20]['MIDIChannel'], $track[20]['NoteNumber'], $track[20]['Velocity'], $track[20]['_time']));
check('format0 running note on vel 0 (2 byte delta)', array(480, 9, 60, 0, 480), array($track[21]['DeltaTime'], $track[21]['EventType'], $track[21]['NoteNumber'], $track[21]['Velocity'], $track[21]['_time']));
check('format0 running event _length', 4, $track[21]['_length']);
check('format0 running note on', array(9, 64, 80), array($track[22]['EventType'], $track[22]['NoteNumber'], $track[22]['Velocity']));
check('format0 note off', array(128, 8, 1, 64, 64, 608), array($track[23]['DeltaTime'], $track[23]['EventType'], $track[23]['MIDIChannel'], $track[23]['NoteNumber'], $track[23]['Velocity'], $track[23]['_time']));
check('format0 ch16 note on', array(9, 16, 36, 127), array($track[24]['EventType'], $track[24]['MIDIChannel'], $track[24]['NoteNumber'], $track[24]['Velocity']));
check('format0 polyphonic aftertouch', array(10, 16, 36, 48), array($track[25]['EventType'], $track[25]['MIDIChannel'], $track[25]['NoteNumber'], $track[25]['Amount']));
check('format0 channel pressure', array(13, 16, 32), array($track[26]['EventType'], $track[26]['MIDIChannel'], $track[26]['Amount']));
check('format0 running channel pressure', array(13, 16, 80), array($track[27]['EventType'], $track[27]['MIDIChannel'], $track[27]['Amount']));
check('format0 pitch bend', array(14, 16, 0, 8191, -8192), array($track[28]['EventType'], $track[28]['MIDIChannel'], $track[28]['Value'], $track[29]['Value'], $track[30]['Value']));
check('format0 ch16 note off', array(8, 16, 36, 0), array($track[31]['EventType'], $track[31]['MIDIChannel'], $track[31]['NoteNumber'], $track[31]['Velocity']));
check('format0 end of track (4 byte delta)', array(0x0FFFFFFF, 0x2F, '', 608 + 0x0FFFFFFF), array($track[32]['DeltaTime'], $track[32]['MetaEventType'], $track[32]['MetaEventData'], $track[32]['_time']));
check('format0 last event ends at chunk end', strlen($data), $track[32]['_offset'] + $track[32]['_length']);
check('format0 build with running status: byte-identical', bin2hex($data), bin2hex($midi->build(array('runningstatus' => true))));
$full = $midi->build();
check('format0 build without running status: 13 status bytes more', strlen($data) + 13, strlen($full));
check('format0 build without running status: same events', eventFields($track), eventFields(trackOf(parseMIDI($full), 0)));

// format1.mid: three tracks and unknown chunks
list($status, $midi, $stderr) = parseChild('format1.mid');
$data = readData('format1.mid');
check('format1 parse exit status', 0, $status);
check('format1 header', array('Format' => 1, 'NumberOfTracks' => 3, 'DivisionFlag' => 0, 'Division' => 96), $midi->header['header']);
check('format1 track count', 3, count($midi->tracks));
check('format1 unknown chunk warnings', 3, substr_count($stderr, 'skipped'));
check('format1 unknown chunks', array(array('XUNK', 3, 'abc', 0), array('XEMP', 0, '', 2), array('XEND', 5, '12345', 3)),
      array_map(function ($c) { return array($c['type'], $c['length'], $c['unknown'], $c['_trackIndex']); }, $midi->unknown_chunks));
check('format1 track offsets', array(14 + 11, 14 + 11 + 8 + 33, 14 + 11 + 8 + 33 + 8 + 48 + 8), array_map(function ($t) { return $t['_offset']; }, $midi->tracks));
check('format1 track lengths', array(33, 48, 24), array_map(function ($t) { return $t['length']; }, $midi->tracks));
$t0 = trackOf($midi, 0);
check('format1 conductor', array('conductor', "\x0F\x42\x40", "\x04\x02\x18\x08", 384), array($t0[0]['MetaEventData'], $t0[1]['MetaEventData'], $t0[2]['MetaEventData'], $t0[3]['_time']));
$t1 = trackOf($midi, 1);
check('format1 track1 events', 12, count($t1));
check('format1 track1 running chord', array(array(60, 64), array(64, 64), array(67, 64)),
      array(array($t1[2]['NoteNumber'], $t1[2]['Velocity']), array($t1[3]['NoteNumber'], $t1[3]['Velocity']), array($t1[4]['NoteNumber'], $t1[4]['Velocity'])));
check('format1 track1 running note off', array(9, 67, 0, 96), array($t1[7]['EventType'], $t1[7]['NoteNumber'], $t1[7]['Velocity'], $t1[7]['_time']));
check('format1 track1 lyric', array(0x05, 'la'), array($t1[8]['MetaEventType'], $t1[8]['MetaEventData']));
check('format1 track1 note after lyric', array(9, 62, 64, 192), array($t1[9]['EventType'], $t1[9]['NoteNumber'], $t1[9]['Velocity'], $t1[9]['_time']));
check('format1 track1 end', 384, $t1[11]['_time']);
$t2 = trackOf($midi, 2);
check('format1 track2 drums channel 10', array(10, 10, 10, 10, 10), array_map(function ($e) { return $e['MIDIChannel']; }, array_slice($t2, 0, 5)));
check('format1 track2 end', 384, $t2[5]['_time']);
check('format1 build with running status: byte-identical', bin2hex($data), bin2hex($midi->build(array('runningstatus' => true))));
$full = parseQuiet($midi->build());
check('format1 build without running status: same events', array(eventFields($t0), eventFields($t1), eventFields($t2)),
      array(eventFields(trackOf($full, 0)), eventFields(trackOf($full, 1)), eventFields(trackOf($full, 2))));

// smpte.mid: negative division
$data = readData('smpte.mid');
$midi = parseMIDI($data);
check('smpte division', array(1, 0x6728), array($midi->header['header']['DivisionFlag'], $midi->header['header']['Division']));
$track = trackOf($midi, 0);
check('smpte offset meta', array(0x54, "\x20\x00\x00\x00\x00"), array($track[0]['MetaEventType'], $track[0]['MetaEventData']));
check('smpte note off velocity', array(8, 64, 40), array($track[2]['EventType'], $track[2]['Velocity'], $track[2]['_time']));
check('smpte build: byte-identical', bin2hex($data), bin2hex($midi->build()));

// xf.mid: XF information header and karaoke chunks
$data = readData('xf.mid');
$midi = parseMIDI($data);
check('xf track count', 1, count($midi->tracks));
check('xf info chunk', array('XFIH', 2, 'XFhd:1999:::::::::', 'XFln:L1:song:::::'),
      array($midi->xfinfo['type'], count($midi->xfinfo['xfinfo']), $midi->xfinfo['xfinfo'][0]['MetaEventData'], $midi->xfinfo['xfinfo'][1]['MetaEventData']));
$km = $midi->xfkaraoke['xfkaraoke'];
check('xf karaoke events', array(array(0x07, '&s', 0), array(0x05, 'ka', 96), array(0x05, 'ra', 192), array(0x2F, null, 192)),
      array_map(function ($e) { return array($e['MetaEventType'], isset($e['MetaEventData']) ? $e['MetaEventData'] : null, $e['_time']); }, $km));
check('xf build: byte-identical', bin2hex($data), bin2hex($midi->build()));

/*
 * dump: every data file, every option, no PHP warnings
 */
foreach (array('format0.mid', 'format1.mid', 'smpte.mid', 'xf.mid') as $name) {
    list($status, $stdout, $stderr) = runPHP(array('-d', 'error_reporting='.E_ALL, '-r', 'require "IO/MIDI.php"; $m = new IO_MIDI(); $m->parse(file_get_contents($argv[1])); $m->dump(); $m->dump(array("hexdump" => true, "verbose" => true, "measure" => true));', "$datadir/$name"), '');
    check("dump $name: exit status", 0, $status);
    check("dump $name: no warnings", '', trim(preg_replace('/^warning: Unknown chunk .*$/m', '', $stderr)));
    check("dump $name: header", 0, strpos($stdout, "HEADER:\n  Format: "));
}
list($status, $stdout, $stderr) = runPHP(array('sample/mididump.php', '-f', "$datadir/format0.mid", '-m'), '');
check('dump format0: time signature 3/8', true, strpos($stdout, 'MetaEventData:3/8(03031808)') !== false);
check('dump format0: SysEx', true, strpos($stdout, 'SystemEx:(7e7f0901f7)') !== false);
check('dump format0: unknown meta type', true, strpos($stdout, 'MetaEventType:33, MetaEventData:(00)') !== false);
check('dump format0: measure', true, strpos($stdout, '=== Measure:1') !== false);
list($status, $stdout, $stderr) = runPHP(array('sample/mididump.php', '-f', "$datadir/xf.mid"), '');
check('dump xf: karaoke track', true, strpos($stdout, "TRACK[karaoke]:") !== false && strpos($stdout, "MetaEventData:ka(6b61)") !== false);

/*
 * broken input: an exception, no hang
 */
set_time_limit(10);
foreach (array('truncated_header.mid', 'truncated_track.mid', 'truncated_vlq.mid') as $name) {
    try {
        parseMIDI(readData($name));
        $e = null;
    } catch (Exception $e) {
    }
    check("$name: exception", true, $e instanceof Exception);
    list($status, $stdout, $stderr) = runPHP(array('sample/mididump.php', '-f', "$datadir/$name"), '');
    check("$name: mididump exit status", 1, $status);
    check("$name: mididump no PHP warnings", false, strpos($stderr, 'Warning') !== false || strpos($stderr, 'Fatal') !== false);
}
// every prefix of format0.mid: no chunk read (0-3 bytes, or 0-3 bytes after MThd) or an exception
$data = readData('format0.mid');
$warnings = 0;
set_error_handler(function () use (&$warnings) { $warnings++; return true; });
$thrown = 0;
for ($n = 0; $n < strlen($data); $n++) {
    try {
        parseMIDI(substr($data, 0, $n));
    } catch (Exception $e) {
        $thrown++;
    }
}
restore_error_handler();
check('format0 prefixes: warnings', 0, $warnings);
check('format0 prefixes: exceptions', strlen($data) - 8, $thrown);
set_time_limit(0);

/*
 * sample tools on the test data: exit status 0, no warnings, and the result
 */
function runSample($tool, $name, $args = array()) {
    global $datadir;
    list($status, $stdout, $stderr) = runPHP(array_merge(array('-d', 'error_reporting='.E_ALL, "sample/$tool.php", '-f', "$datadir/$name"), $args), '');
    $stderr = trim(preg_replace('/^warning: Unknown chunk .*$/m', '', $stderr));
    check("$tool $name ".implode(' ', $args).": exit status", 0, $status);
    return array($stdout, $stderr);
}
function allEvents($midi) {
    $ret = array();
    foreach ($midi->tracks as $t) {
        $ret = array_merge($ret, $t['track']);
    }
    return $ret;
}
foreach (array('format0.mid', 'format1.mid', 'smpte.mid', 'xf.mid') as $name) {
    $data = readData($name);
    list($out, $err) = runSample('midiecho', $name, array('-r'));
    check("midiecho -r $name: warnings", '', $err);
    if ($name !== 'xf.mid') { // -r also drops the repeated 0xFF in XF chunks
        check("midiecho -r $name: byte-identical", bin2hex($data), bin2hex($out));
    }
    list($out, $err) = runSample('midiecho', $name);
    check("midiecho $name: warnings", '', $err);
    check("midiecho $name: same events", eventFields(allEvents(parseQuiet($data))), eventFields(allEvents(parseQuiet($out))));
    list($out, $err) = runSample('midiinfo', $name);
    check("midiinfo $name: warnings", '', $err);
    list($out, $err) = runSample('midilyric', $name, array('-c', '-t', '-F'));
    check("midilyric $name: warnings", '', $err);
    list($out, $err) = runSample('mididump', $name, array('-h', '-v', '-m'));
    check("mididump -h -v -m $name: warnings", '', $err);
}
list($out, $err) = runSample('midiinfo', 'format0.mid');
check('midiinfo format0: channels', true, strpos($out, "Channels: 1 16") !== false);
check('midiinfo format0: program', true, strpos($out, "Program: 6(") !== false);
check('midiinfo format0: key range ch1', true, strpos($out, "KeyRange: 60 <-> 64") !== false);
check('midiinfo format0: pitch bend range ch16', true, strpos($out, "PitchBendCount: 3  PitchBendRange: -8192 <-> 8191") !== false);
list($out, $err) = runSample('midilyric', 'xf.mid', array('-c'));
check('midilyric xf: track and karaoke lyrics', '3', trim($out));
list($out, $err) = runSample('midilyric', 'format1.mid', array('-t'));
check('midilyric format1 -t', true, strpos($out, "[8,dt:96,t:96]:la") !== false);

// midiformat: format 1 -> 0 merges by time, one End of Track at 384
list($out, $err) = runSample('midiformat', 'format1.mid', array('-v', '0'));
check('midiformat format1 -> 0: warnings', '', $err);
$m = parseQuiet($out);
$t = trackOf($m, 0);
check('midiformat format1 -> 0: header', array(0, 1), array($m->header['header']['Format'], $m->header['header']['NumberOfTracks']));
check('midiformat format1 -> 0: events', (4 - 1) + (12 - 1) + (6 - 1) + 1, count($t));
check('midiformat format1 -> 0: end', array(0x2F, 384), array($t[count($t) - 1]['MetaEventType'], $t[count($t) - 1]['_time']));
// format 0 -> 1: the conductor track would end with a delta time over
// 0x0FFFFFFF (format0.mid ends with the largest delta), which SMF can not hold
list($status, $stdout, $stderr) = runPHP(array('sample/midiformat.php', '-f', "$datadir/format0.mid", '-v', '1'), '');
check('midiformat format0 -> 1: delta time too large', array(1, ''),
      array($status, trim(preg_replace('/^warning: Unknown chunk .*$/m', '', str_replace('variable-length quantity 268436063 exceeds 0x0FFFFFFF', '', $stderr)))));
// format 0 -> 1: conductor + channels 1 and 16 (format0.mid with the last delta time 0)
$data = file_get_contents("$datadir/format0.mid");
$pos = strrpos($data, "\xFF\xFF\xFF\x7F\xFF\x2F\x00");
$tmpfile = tempnam(sys_get_temp_dir(), 'iomidi');
file_put_contents($tmpfile, substr_replace($data, "\x80\x80\x80\x00", $pos, 4)); // 4-byte VLQ of 0, same chunk length
list($status, $out, $err) = runPHP(array('sample/midiformat.php', '-f', $tmpfile, '-v', '1'), '');
unlink($tmpfile);
check('midiformat format0 -> 1: exit status', 0, $status);
check('midiformat format0 -> 1: warnings', '', trim(preg_replace('/^warning: Unknown chunk .*$/m', '', $err)));
$m = parseQuiet($out);
check('midiformat format0 -> 1: header', array(1, 3), array($m->header['header']['Format'], $m->header['header']['NumberOfTracks']));
check('midiformat format0 -> 1: channels', array(array(1), array(16)),
      array(array_values(array_unique(array_map(function ($e) { return $e['MIDIChannel']; }, array_slice(trackOf($m, 1), 0, -1)))),
            array_values(array_unique(array_map(function ($e) { return $e['MIDIChannel']; }, array_slice(trackOf($m, 2), 0, -1))))));
check('midiformat format0 -> 1: conductor has no channel events', 0, count(array_filter(trackOf($m, 0), function ($e) { return isset($e['MIDIChannel']); })));

// midigrep -c 1 keeps channel 1 and the meta / SysEx events, total time unchanged
list($out, $err) = runSample('midigrep', 'format0.mid', array('-c', '1'));
check('midigrep -c 1: warnings', '', $err);
$t = trackOf(parseQuiet($out), 0);
check('midigrep -c 1: no channel 16', 0, count(array_filter($t, function ($e) { return isset($e['MIDIChannel']) && $e['MIDIChannel'] !== 1; })));
check('midigrep -c 1: events', 33 - 8, count($t));
check('midigrep -c 1: end time', 608 + 0x0FFFFFFF, $t[count($t) - 1]['_time']);
list($out, $err) = runSample('midigrep', 'format0.mid', array('-C', '1', '-r'));
$t = trackOf(parseQuiet($out), 0);
check('midigrep -C 1: no channel 1', 0, count(array_filter($t, function ($e) { return isset($e['MIDIChannel']) && $e['MIDIChannel'] === 1; })));
check('midigrep -C 1: events', 33 - 15, count($t));
check('midigrep -C 1: end time', 608 + 0x0FFFFFFF, $t[count($t) - 1]['_time']);

// midireplace -c 1=16
list($out, $err) = runSample('midireplace', 'format0.mid', array('-c', '1=16'));
check('midireplace: warnings', '', $err);
$t = trackOf(parseQuiet($out), 0);
check('midireplace: every channel event on 16', 23, count(array_filter($t, function ($e) { return isset($e['MIDIChannel']) && $e['MIDIChannel'] === 16; })));

// midimetadelete: -t 5 removes lyrics only, no -t removes every meta event
list($out, $err) = runSample('midimetadelete', 'format1.mid', array('-t', '5'));
check('midimetadelete -t 5: warnings', '', $err);
$m = parseQuiet($out);
check('midimetadelete -t 5: no lyric', array(4, 11, 6), array(count(trackOf($m, 0)), count(trackOf($m, 1)), count(trackOf($m, 2))));
list($out, $err) = runSample('midimetadelete', 'format0.mid');
check('midimetadelete all: no meta', 0, count(array_filter(trackOf(parseQuiet($out), 0), function ($e) { return isset($e['MetaEventType']); })));

// midiprogram, midiprogramzero, midivelocity
foreach (array('midiprogram', 'midiprogramzero') as $tool) {
    list($out, $err) = runSample($tool, 'format1.mid', array('-p', '3'));
    check("$tool format1: warnings", '', $err);
    $m = parseQuiet($out);
    $t1 = trackOf($m, 1);
    $t2 = trackOf($m, 2);
    check("$tool format1: programs", array(4, 4), array($t1[1]['ProgramNumber'], $t2[0]['ProgramNumber']));
}
list($out, $err) = runSample('midivelocity', 'format0.mid', array('-v', '100', '-c', '16'));
check('midivelocity: warnings', '', $err);
$t = trackOf(parseQuiet($out), 0);
check('midivelocity -c 16: only channel 16 note on with velocity', array(100, 100, 0, 80), array($t[24]['Velocity'], $t[20]['Velocity'], $t[21]['Velocity'], $t[22]['Velocity']));

// midisysexadd -o: inserted after that event index
list($out, $err) = runSample('midisysexadd', 'smpte.mid', array('-s', '4300F7,4301F7', '-o', '1'));
check('midisysexadd -o: warnings', '', $err);
$t = trackOf(parseQuiet($out), 0);
check('midisysexadd -o 1', array(6, "\x43\x00\xF7", "\x43\x01\xF7", 8), array(count($t), $t[2]['SystemEx'], $t[3]['SystemEx'], $t[4]['EventType']));

// Reusing the parser must give the same output as parsing the second file alone.
$used = new IO_MIDI();
$used->parse(file_get_contents(__DIR__.'/data/format1.mid'));
$second = file_get_contents(__DIR__.'/data/format0.mid');
$used->parse($second);
$fresh = new IO_MIDI();
$fresh->parse($second);
check('parse twice: second file only', $fresh->build(), $used->build());

/*
 * variable-length quantities: at most 4 bytes
 */
$midi = parseMIDI(mthd(0, 1, 480).mtrk("\xFF\xFF\xFF\x7F\xFF\x2F\x00"));
check('4-byte delta time', 0x0FFFFFFF, $midi->tracks[0]['track'][0]['DeltaTime']);
try {
    parseMIDI(mthd(0, 1, 480).mtrk("\x80\x80\x80\x80\x00\xFF\x2F\x00"));
    $e = null;
} catch (Exception $e) {
}
check('5-byte delta time', 'variable-length quantity longer than 4 bytes at offset 22',
      $e instanceof Exception ? $e->getMessage() : null);
try {
    $midi = new IO_MIDI();
    $midi->putVaribleLengthValue(new IO_Bit(), 0x10000000);
    $e = null;
} catch (Exception $e) {
}
check('put 0x10000000', 'variable-length quantity 268435456 exceeds 0x0FFFFFFF',
      $e instanceof Exception ? $e->getMessage() : null);

/*
 * controller names 80-90 (GP controllers 5-8, portamento control, HR velocity prefix)
 */
$midi = new IO_MIDI();
check('controller names 80-90',
      array('GeneralPurpose5', 'GeneralPurpose8', 'PortamentoControl', 'User85', 'HighResolutionVelocityPrefix', 'User90'),
      array_map(function ($n) use ($midi) { return $midi->controller_type_name[$n]; }, array(80, 83, 84, 85, 88, 90)));

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
