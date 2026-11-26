<?php

require_once dirname(__FILE__).'/../IO/MIDI.php';

$options = getopt("f:ctF");

if ((isset($options['f']) === false) || (is_readable($options['f']) === false)) {
    echo "Usage: php midilyric.php -f <midi_file> [-ctF]\n";
    echo "ex) php midilyric.php -f test.mid -c -F\n";
    exit(1);
}

$filename = $options['f'];

$countFlag = false;
$textFlag = false;
$filenameFlag = false;
if (isset($options['c'])) {
    $countFlag = true;
}
if (isset($options['t'])) {
    $textFlag = true;
}
if (isset($options['F'])) {
    $filenameFlag = true;
}


$mididata = file_get_contents($filename);

$midi = new IO_MIDI();
try {
    $midi->parse($mididata);
} catch (Exception $e) {
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}

$tracks = $midi->tracks;
if ($midi->xfkaraoke) {
   $tracks = array_merge($tracks, array(array('track' =>  $midi->xfkaraoke["xfkaraoke"])));
}

$count = 0;

if ($filenameFlag) {
   echo $filename;
}

if ($countFlag) {
   echo " ";
}
if ($textFlag) {
   echo "\n";
}

foreach ($tracks as $idx => $track) {
    $currentTime = 0;
    foreach ($track['track'] as $key => $chunk) {
        if(isset($chunk['MetaEventType']) && $chunk['MetaEventType'] == 0x5){
	    if ($textFlag) {
                $dt = $chunk['_time'] - $currentTime;
		$currentTime = $chunk['_time'];
	        $value = $chunk["MetaEventData"]."\n";
                echo "[$key,dt:$dt,t:$currentTime]:".mb_convert_encoding( $value, "UTF-8" , "SJIS");
            }
	    $count ++;
        }
    }
}

if ($countFlag) {
    echo $count."\n";
}
