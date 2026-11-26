<?php

require_once dirname(__FILE__).'/../IO/MIDI.php';

$options = getopt("f:p:");

$program_number = 0;
if ((isset($options['f']) === false) || (is_readable($options['f']) === false)) {
    echo "Usage: php midiprogramzero.php -f <midi_file> -p <program_number>\n";
    echo "ex) php midiprogramzero.php -f in.mid -p 0\n";
    exit(1);
}
$program_number = isset( $options['p'] )  ? (int)$options['p'] : 0 ;

$mididata = file_get_contents($options['f']);

$midi = new IO_MIDI();
try {
    $midi->parse($mididata);
} catch (Exception $e) {
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}

$res = [];

foreach ($midi->tracks as $key => &$value) {
	foreach ($value["track"] as $key2 => &$value2) {
		if(isset($value2["ProgramNumber"])){
			$value2["ProgramNumber"] = $program_number ;
		}
	}
}

unset($value);
unset($value2);

$opts = array();

//$opts['runningstatus'] = true;

try {
    echo $midi->build($opts);
} catch (Exception $e) {
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}
