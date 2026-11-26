<?php

require_once dirname(__FILE__).'/../IO/MIDI.php';

$options = getopt("f:hvm");

if ((isset($options['f']) === false) || (is_readable($options['f']) === false)) {
    fprintf(STDERR, "Usage: php mididump.php -f <midi_file> [-h]\n");
    fprintf(STDERR, "ex) php mididump.php -f test.mid -h \n");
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

$opts = array();
if (isset($options['h'])) {
    $opts['hexdump'] = true;
}
if (isset($options['v'])) {
    $opts['verbose'] = true;
}
if (isset($options['m'])) { // 小節
    $opts['measure'] = true;
}

$midi->dump($opts);
