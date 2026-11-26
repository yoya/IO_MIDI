<?php

require_once dirname(__FILE__).'/../IO/MIDI.php';

$options = getopt("f:s:o:t:");

if ((isset($options['f']) === false) || (is_readable($options['f']) === false) || (isset($options['s']) === false)) {
    echo "Usage: php midisysexadd.php -f <midi_file> -s <sysex sequence> [-o offset]\n";
    echo "ex) php midisysexadd.php -f in.mid -s 4300010203 \n";
    echo "ex) php midisysexadd.php -f in.mid -s 4300010203 -o 10\n";
    echo "ex) php midisysexadd.php -f in.mid -s 4300010203 -t 480\n";
    exit(1);
}

$mididata = file_get_contents($options['f']);

$sysexList = array();
foreach (explode(',', $options['s']) as $sysex) {
    $sysexList []= array(
          'DeltaTime' => 0,
          'EventType' => 15,
          'SystemEx' => hex2bin(trim($sysex))
    );
}

$offset = isset($options['o'])?((int)$options['o']):0;
$time = isset($options['t'])?((int)$options['t']):null;

$midi = new IO_MIDI();
try {
    $midi->parse($mididata);
} catch (Exception $e) {
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}
$res = [];

foreach ($midi->tracks as $key => &$value) {
	$first_key = $key;
	break;
}

$track = $midi->tracks[$first_key]["track"];

if (! is_null($time)) {
    // insert before the first event later than $time
    $n = count($track);
    $insert = $n;
    foreach ($track as $o => $v) {
        if ($time < $v['_time']) {
            $insert = $o;
            break;
        }
    }
    // past the end: insert before End of Track (it moves to $time if earlier)
    if (($insert === $n) && ($n > 0) && isset($track[$n - 1]['MetaEventType']) &&
        ($track[$n - 1]['MetaEventType'] === 0x2F)) {
        $insert = $n - 1;
    }
    $prev_time = ($insert > 0) ? $track[$insert - 1]['_time'] : 0;
    $sysexList[0]['DeltaTime'] = $time - $prev_time;
    if ($insert < $n) {
        $track[$insert]['DeltaTime'] = max(0, $track[$insert]['DeltaTime'] - $sysexList[0]['DeltaTime']);
    }
    $offset = $insert - 1;
}

array_splice($track, $offset+1, 0, $sysexList);
$midi->tracks[$first_key]["track"] = $track;

$opts = array();

//$opts['runningstatus'] = true;

try {
    echo $midi->build($opts);
} catch (Exception $e) {
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}
