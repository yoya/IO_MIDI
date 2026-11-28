<?php
/*
 * generate the synthetic test data in this directory (SMF, built from the spec)
 * usage: php tests/data/make.php
 *   every run writes the same bytes.
 */

$dir = dirname(__FILE__);

function vlq($v) {
    $b = chr($v & 0x7f);
    for ($v >>= 7; $v > 0; $v >>= 7) {
        $b = chr(0x80 | ($v & 0x7f)).$b;
    }
    return $b;
}

function chunk($type, $body) {
    return $type.pack('N', strlen($body)).$body;
}

function mthd($format, $ntracks, $division) {
    return chunk('MThd', pack('nnn', $format, $ntracks, $division));
}

function meta($type, $data) {
    return "\xFF".chr($type).vlq(strlen($data)).$data;
}

$eot = meta(0x2F, '');
$files = array();

/*
 * format0.mid: format 0, division 480, every channel event type,
 * running status wherever the status repeats, SysEx split in F0/F7,
 * long meta data (2 byte length), unknown meta type, 4 byte delta time.
 */
$text = str_repeat('0123456789', 20); // 200 bytes
$track = vlq(0).meta(0x03, 'format0')
       . vlq(0).meta(0x01, $text)
       . vlq(0).meta(0x51, "\x07\xA1\x20")          // tempo 500000
       . vlq(0).meta(0x58, "\x03\x03\x18\x08")      // 3/8
       . vlq(0).meta(0x59, "\xFF\x00")              // F major
       . vlq(0).meta(0x21, "\x00")                  // MIDI port (no name in the table)
       . vlq(0)."\xF0".vlq(5)."\x7E\x7F\x09\x01\xF7" // GM System On
       . vlq(0)."\xF0".vlq(3)."\x43\x10\x4C"        // SysEx, first part
       . vlq(0)."\xF7".vlq(2)."\x00\xF7"            // SysEx, continued
       . vlq(0)."\xB0\x00\x00"                      // CC0 bank select LSB=0
       . vlq(0)."\x20\x00"                          // (running) CC32 Value=0
       . vlq(0)."\xC0\x05"                          // program 6
       . vlq(0)."\xB0\x07\x64"                      // CC7 Value=100
       . vlq(0)."\x0A\x40"                          // (running) CC10 Value=64
       . vlq(0)."\x65\x00"                          // (running) CC101 MSB=0
       . vlq(0)."\x64\x00"                          // (running) CC100 LSB=0
       . vlq(0)."\x06\x0C"                          // (running) CC6 Value=12
       . vlq(0)."\x63\x01"                          // (running) CC99 MSB=1
       . vlq(0)."\x62\x02"                          // (running) CC98 LSB=2
       . vlq(0)."\x01\x10"                          // (running) CC1 LSB=16
       . vlq(0)."\x90\x3C\x64"                      // note on 60 vel 100
       . vlq(480)."\x3C\x00"                        // (running) note on 60 vel 0
       . vlq(0)."\x40\x50"                          // (running) note on 64 vel 80
       . vlq(128)."\x80\x40\x40"                    // note off 64
       . vlq(0)."\x9F\x24\x7F"                      // ch16 note on 36 vel 127
       . vlq(0)."\xAF\x24\x30"                      // ch16 polyphonic aftertouch
       . vlq(0)."\xDF\x20"                          // ch16 channel pressure
       . vlq(0)."\x50"                              // (running) channel pressure
       . vlq(0)."\xEF\x00\x40"                      // ch16 pitch bend 0
       . vlq(0)."\x7F\x7F"                          // (running) +8191
       . vlq(0)."\x00\x00"                          // (running) -8192
       . vlq(0)."\x8F\x24\x00"                      // ch16 note off 36
       . vlq(0x0FFFFFFF).$eot;                      // largest delta time
$files['format0.mid'] = mthd(0, 1, 480).chunk('MTrk', $track);

/*
 * format1.mid: format 1, 3 tracks, division 96, running status,
 * unknown chunks before a track, between tracks and at the end (odd size).
 */
$tr0 = vlq(0).meta(0x03, 'conductor')
     . vlq(0).meta(0x51, "\x0F\x42\x40")            // tempo 1000000
     . vlq(0).meta(0x58, "\x04\x02\x18\x08")        // 4/4
     . vlq(384).$eot;
$tr1 = vlq(0).meta(0x03, 'piano')
     . vlq(0)."\xC0\x00"
     . vlq(0)."\x90\x3C\x40"
     . vlq(0)."\x40\x40"
     . vlq(0)."\x43\x40"
     . vlq(96)."\x3C\x00"
     . vlq(0)."\x40\x00"
     . vlq(0)."\x43\x00"
     . vlq(0).meta(0x05, 'la')                      // lyric
     . vlq(96)."\x90\x3E\x40"
     . vlq(96)."\x3E\x00"
     . vlq(96).$eot;
$tr2 = vlq(0)."\xC9\x00"                            // drums, channel 10
     . vlq(0)."\x99\x24\x7F"
     . vlq(48)."\x89\x24\x00"
     . vlq(48)."\x99\x26\x60"
     . vlq(48)."\x89\x26\x00"
     . vlq(240).$eot;
$files['format1.mid'] = mthd(1, 3, 96)
                      . chunk('XUNK', "abc")
                      . chunk('MTrk', $tr0)
                      . chunk('MTrk', $tr1)
                      . chunk('XEMP', "")
                      . chunk('MTrk', $tr2)
                      . chunk('XEND', "12345");

/*
 * smpte.mid: SMPTE division (-25 fps, 40 ticks/frame), SMPTE offset meta
 */
$files['smpte.mid'] = mthd(0, 1, 0xE728)
                    . chunk('MTrk', vlq(0).meta(0x54, "\x20\x00\x00\x00\x00")
                            . vlq(0)."\x90\x3C\x40".vlq(40)."\x80\x3C\x40".vlq(0).$eot);

/*
 * xf.mid: format 0 with the XF information header and XF karaoke chunks
 */
$xfih = vlq(0).meta(0x01, 'XFhd:1999:::::::::')
      . vlq(0).meta(0x01, 'XFln:L1:song:::::');
$xfkm = vlq(0).meta(0x07, '&s')
      . vlq(96).meta(0x05, 'ka')
      . vlq(96).meta(0x05, 'ra')
      . vlq(0).$eot;
$files['xf.mid'] = mthd(0, 1, 96)
                 . chunk('MTrk', vlq(0).meta(0x05, 'o')
                         . vlq(0)."\x90\x3C\x40".vlq(192)."\x80\x3C\x00".vlq(0).$eot)
                 . chunk('XFIH', $xfih)
                 . chunk('XFKM', $xfkm);

/*
 * broken inputs
 */
$f0 = $files['format0.mid'];
$files['truncated_track.mid'] = substr($f0, 0, 14 + 8 + 40);  // ends inside an event
$files['truncated_header.mid'] = substr($f0, 0, 10);          // MThd body cut
$files['truncated_vlq.mid'] = mthd(0, 1, 480).chunk('MTrk', vlq(0)."\x90\x3C\x40\x81");

foreach ($files as $name => $data) {
    file_put_contents("$dir/$name", $data);
}
