<?php

require_once dirname(__FILE__).'/../IO/MIDI.php';
require_once dirname(__FILE__).'/../IO/MIDI/GM.php';

$options = getopt("f:");

if ((isset($options['f']) === false) || (is_readable($options['f']) === false)) {
    echo "Usage: php midiinfo.php -f <midi_file>\n";
    echo "ex) php midiinfo.php -f test.mid\n";
    exit(1);
}

$mididata = file_get_contents($options['f']);

$midi = new IO_MIDI();
try {
    $midi->parse($mididata);
} catch (Exception $e) {
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}

$tracks = $midi->tracks;
if ($midi->header === null) { // no MThd
    echo "Header: (none)".PHP_EOL;
} else {
    $header = $midi->header['header'];
    echo "Header:".PHP_EOL;
    echo "  NumberOfTracks: ".$header['NumberOfTracks'].PHP_EOL;
    echo "  Division: ".$header['Division'].PHP_EOL;
}
echo "Tracks:".PHP_EOL;
foreach ($tracks as $idx => $track) {
    $channelTable = array();
    $programTable = array();
    $noteOnTable = array();
    $noteOffTable = array();
    $noteOnTable = array();
    $noteKeyTable = array();
    $pitchbendTable =  array();
    $pitchbendRangeTable =  array();
    $controllerTypeTable = array();
    //
    echo "  Track[$idx]:".PHP_EOL;
    foreach ($track['track'] as $chunk) {
        if ($chunk['EventType'] != 0xF) {
            $channel = $chunk['MIDIChannel'];
            if (isset($channelTable[$channel]) === false) {
                $channelTable[$channel] = true;
                if (isset($noteOnTable[$channel]) === false) {
                    $noteOnTable[$channel] = 0;
                }
                if (isset($noteOffTable[$channel]) === false) {
                    $noteOffTable[$channel] = 0;
                }
                if (isset($noteKeyTable[$channel]) === false) {
                    $noteKeyTable[$channel] = array();
                }
                if (isset($pitchbendTable[$channel]) === false) {
                    $pitchbendTable[$channel] = 0;
                }
                if (isset($pitchbendRangeTable[$channel]) === false) {
                    $pitchbendRangeTable[$channel] = array();
                }
                if (isset($controllerTypeTable[$channel]) === false) {
                    $controllerTypeTable[$channel] = array();
                }
            }
            switch ($chunk['EventType']) {
              case 0x8: // Note Off
                $noteOffTable[$channel] ++;
                break;
              case 0x9: // Note On
                if ($chunk['Velocity'] === 0) { // Note On with velocity 0 is Note Off
                    $noteOffTable[$channel] ++;
                    break;
                }
                $noteOnTable[$channel] ++;
                $keynumber = $chunk['NoteNumber'];
                if (isset($noteKeyTable[$channel][$keynumber])) {
                    $noteKeyTable[$channel][$keynumber] ++;
                } else {
                    $noteKeyTable[$channel][$keynumber] = 1;
                }
                break;
              case 0xB: // Controller
                $controllerType = $chunk['ControllerType'];
                if (isset($controllerTypeTable[$channel][$controllerType])) {
                    $controllerTypeTable[$channel][$controllerType] ++;
                } else {
                    $controllerTypeTable[$channel][$controllerType] = 1;
                }
                break;
              case 0xC: // Program Change
                if (isset($programTable[$channel])) {
                    $programTable[$channel] []= $chunk['ProgramNumber'];
                } else {
                    $programTable[$channel] = array($chunk['ProgramNumber']);
                }
                break;
              case 0xE: // Pitch Bend Event
                $pitchbendTable[$channel] ++;
                $value = $chunk['Value'];
                if (isset($pitchbendRangeTable[$channel][$value])) {
                    $pitchbendRangeTable[$channel][$value] ++;
                } else {
                    $pitchbendRangeTable[$channel][$value] = 1;
                }
                break;
            }
        }
    }
    $channelList  = array_keys($channelTable);
    sort($channelList);
    echo "    Channels: ".implode(' ', $channelList).PHP_EOL;
    foreach ($channelList as $channel) {
        if (isset($programTable[$channel])) {
            $programs = $programTable[$channel];
        } else {
            $programs = Array('(none)');
        }
        echo "      Channel[$channel]:".PHP_EOL;
        echo "        Program:";
	foreach ($programs as $prog) {
	    $progName = IO_MIDI_GM::getProgramName($prog);
	    echo " $prog($progName)";
        }
	echo PHP_EOL;
        if ($noteOnTable[$channel] === $noteOffTable[$channel]) {
            echo "        NoteOn/OffCount: ".$noteOnTable[$channel];
        } else {
            echo "        NoteOnCount: ".$noteOnTable[$channel];
            echo "  NoteOffCount: ".$noteOffTable[$channel];
        }
        $noteKeyList = array_keys($noteKeyTable[$channel]);
        if (count($noteKeyList) > 0) {
            echo "  KeyRange: ".MIN($noteKeyList)." <-> ".MAX($noteKeyList);
        } else {
            echo "  KeyRange: (none)";
        }
        echo PHP_EOL;
        if ($pitchbendTable[$channel] > 0) {
            $pitchbendRangeList = array_keys($pitchbendRangeTable[$channel]);
            echo "        PitchBendCount: ".$pitchbendTable[$channel];
            echo "  PitchBendRange: ".MIN($pitchbendRangeList)." <-> ".MAX($pitchbendRangeList);
        } else {
            echo "        PitchBend: (none)";
        }
        echo PHP_EOL;
        if (count($controllerTypeTable) > 0) {
            $controllerTypeList = array_keys($controllerTypeTable[$channel]);
            sort($controllerTypeList);
            echo "        ControllerType: ".implode(' ', $controllerTypeList);
        } else {
            echo "        ControllerType: (none)";
        }
        echo PHP_EOL;
    }
}
