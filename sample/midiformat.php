<?php

require_once dirname(__FILE__).'/../IO/MIDI.php';

$options = getopt("f:v:");

function usage() {
    echo "Usage: php midiformat.php -f <midi_file> -v <smf version>\n";
    echo "ex) php midiformat.php -f in.mid -v 0\n";
    echo "ex) php midiformat.php -f in.mid -v 1\n";
}

if ((isset($options['f']) === false) || (is_readable($options['f']) === false) || (isset($options['v']) === false)) {
    usage();
    exit(1);
}

$mididata = file_get_contents($options['f']);
$smf_version = (int)$options['v'];

if (($smf_version !== 0) && ($smf_version !== 1)) {
    fprintf(STDERR, "smf_version:$smf_version is not implemented yet.");
    usage();
    exit(1);
}

$midi = new IO_MIDI();
try {
    $midi->parse($mididata);
} catch (Exception $e) {
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}

if ($midi->header['header']['Format'] === $smf_version) {
    fprintf(STDERR, "Warning: smf version($smf_version) remain unchanged.\n");
    echo $mididata;
    exit(0);
}

if ($smf_version === 1) {
    // format 1 routine: split the format 0 track into a conductor track
    // (meta events and SysEx) and one track per MIDI channel (in channel
    // order). Each track ends with its own End of Track at the end time.
    if (($midi->header['header']['Format'] !== 0) || (count($midi->tracks) !== 1)) {
        fprintf(STDERR, "format 1 output needs a format 0 input with one track.\n");
        exit(1);
    }
    $track0 = reset($midi->tracks);
    $splitTracks = array('conductor' => array());
    $endTime = 0;
    $endOfTrack = array('EventType' => 0xF, 'MetaEventType' => 0x2F, 'MetaEventData' => '');
    $advance = 0;
    foreach ($track0['track'] as $event) {
        $advance += $event['DeltaTime'];
        $endTime = max($endTime, $advance);
        if (isset($event['MetaEventType']) && ($event['MetaEventType'] === 0x2F)) {
            $endOfTrack = $event;
            continue;
        }
        $trackKey = isset($event['MIDIChannel']) ? $event['MIDIChannel'] : 'conductor';
        $splitTracks[$trackKey][] = array('time' => $advance, 'event' => $event);
    }
    $conductor = $splitTracks['conductor'];
    unset($splitTracks['conductor']);
    ksort($splitTracks);
    $midi->tracks = array();
    foreach (array_merge(array($conductor), array_values($splitTracks)) as $list) {
        $list []= array('time' => $endTime, 'event' => $endOfTrack);
        $events = array();
        $prev_advance = 0;
        foreach ($list as $value) {
            $event = $value['event'];
            $event['DeltaTime'] = $value['time'] - $prev_advance;
            $prev_advance = $value['time'];
            $events []= $event;
        }
        $track0['track'] = $events;
        $midi->tracks []= $track0;
    }
    $midi->header['header']['Format'] = 1;
    $midi->header['header']['NumberOfTracks'] = count($midi->tracks);
    try {
        echo $midi->build();
    } catch (Exception $e) {
        fprintf(STDERR, "%s\n", $e->getMessage());
        exit(1);
    }
    exit(0);
}

// format 0 routine.

$first_track_key = null;
$first_track_value = null;

// merge all tracks by absolute time. events at the same time keep
// the track order, then the order in the track (stable sort).
// End of Track events are dropped, and one is added at the end.
$allTrack = array();
$endTime = 0;
$endOfTrack = null;
foreach ($midi->tracks as $key => $value) {
    if (is_null($first_track_key)) {
        $first_track_key = $key;
        $first_track_value = $value;
    }
    $advance = 0;
    foreach ($value["track"] as $key2 => $value2) {
        $advance += $value2['DeltaTime'];
        $endTime = max($endTime, $advance);
        if (isset($value2['MetaEventType']) && ($value2['MetaEventType'] === 0x2F)) {
            $endOfTrack = $value2;
            continue;
        }
        $allTrack []= array('time' => $advance, 'seq' => count($allTrack), 'event' => $value2);
    }
}

usort($allTrack, function ($a, $b) {
    if ($a['time'] !== $b['time']) {
        return ($a['time'] < $b['time']) ? -1 : 1;
    }
    return $a['seq'] - $b['seq'];
});

if (is_null($endOfTrack)) {
    $endOfTrack = array('EventType' => 0xF, 'MetaEventType' => 0x2F, 'MetaEventData' => '');
}
$allTrack []= array('time' => $endTime, 'event' => $endOfTrack);

$midi->header['header']['Format'] =$smf_version;
$midi->header['header']['NumberOfTracks'] = 1; // format 0;
$prev_advance = 0;
foreach ($allTrack as $i => $value) {
    $allTrack[$i] = $value['event'];
    $allTrack[$i]['DeltaTime'] = $value['time'] - $prev_advance;
    $prev_advance = $value['time'];
}

$first_track_value['track'] = $allTrack;
$midi->tracks = array($first_track_key => $first_track_value);

$opts = array();

// $opts['runningstatus'] = true;

try {
    echo $midi->build($opts);
} catch (Exception $e) {
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}
