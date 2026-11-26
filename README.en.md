IO_MIDI
=======

Japanese version: [README.md](README.md)

A PHP library for interpreting and editing SMF (Standard MIDI File). It requires IO_Bit.
It reads the event list of each track into arrays (parse), dumps them (dump), and builds an SMF again from the arrays (build).
It also reads and writes the YAMAHA XF extension chunks (XFIH, XFKM).
Not limited in use, free to copy and modify under the MIT license.
Please contact me if it does not work in your environment or if you want new features.

# License

MIT License

# Install

```
% composer require yoya/io_midi
```

IO/MIDI.php loads its own files through include_path.
When installed with Composer, add `vendor/yoya/io_midi` (and `vendor/yoya/io_bit` to run the samples) to include_path.

# Usage

- mididump.php (structure dump. `-h` adds a hex dump, `-v` internal values, `-m` measure separators)

```
% php -d include_path=.:vendor/yoya/io_midi:vendor/yoya/io_bit vendor/yoya/io_midi/sample/mididump.php -f test.mid
HEADER:
  Format: 1
  NumberOfTracks: 2
  DivisionFlag: 0
  Division: 480
TRACK[0]:
  [0]: DeltaTime:0, EventType:15(Meta Event), MetaEventType:81(Set Tempo), MetaEventData:(07a120)
  [1]: DeltaTime:0, EventType:15(Meta Event), MetaEventType:88(Time Signature), MetaEventData:4/4(04021808)
  [2]: DeltaTime:0, EventType:15(Meta Event), MetaEventType:47(End of Track), MetaEventData:()
TRACK[1]:
  [0]: DeltaTime:0, EventType:12(Program Change), MIDIChannel:1, ProgramNumber:1,
  [1]: DeltaTime:0, EventType:11(Controller), MIDIChannel:1, ControllerType:7(MainVolume), Value:100,
  [2]: DeltaTime:0, EventType:12(Program Change), MIDIChannel:2, ProgramNumber:41,
  [3]: DeltaTime:0, EventType:15(Meta Event), MetaEventType:5(Lyric), MetaEventData:la(6c61)
  [4]: DeltaTime:0, EventType:9(Note On), MIDIChannel:1, NoteNumber:60(C5), Velocity:64,
(omit)
```

- midiinfo.php (summary per channel: program, note count, key range, ...)

```
% php -d include_path=.:vendor/yoya/io_midi:vendor/yoya/io_bit vendor/yoya/io_midi/sample/midiinfo.php -f test.mid
Header:
  NumberOfTracks: 2
  Division: 480
Tracks:
  Track[0]:
    Channels: 
  Track[1]:
    Channels: 1 2
      Channel[1]:
        Program: 1(Acoustic Piano)
        NoteOn/OffCount: 2  KeyRange: 60 <-> 64
        PitchBend: (none)
        ControllerType: 7
      Channel[2]:
        Program: 41(Violin)
        NoteOn/OffCount: 1  KeyRange: 67 <-> 67
        PitchBend: (none)
        ControllerType: 
```

- midigrep.php (keep only the events of the given channels)

```
% php -d include_path=.:vendor/yoya/io_midi:vendor/yoya/io_bit vendor/yoya/io_midi/sample/midigrep.php -f test.mid -c 2 > ch2.mid
```

- Using it from PHP (set the velocity of every Note On to 100)

```php
<?php
// IO/MIDI.php loads its own files through include_path
set_include_path('vendor/yoya/io_midi'.PATH_SEPARATOR.get_include_path());
require 'vendor/autoload.php';

$midi = new IO_MIDI();
$midi->parse(file_get_contents('in.mid'));
echo "Format: ".$midi->header['header']['Format'].", Tracks: ".count($midi->tracks).PHP_EOL;

foreach ($midi->tracks as &$track) {
    foreach ($track['track'] as &$event) {
        // Note On (0x9) with velocity > 0
        if ($event['EventType'] === 0x9 && $event['Velocity'] > 0) {
            $event['Velocity'] = 100;
        }
    }
}
unset($track, $event);
file_put_contents('out.mid', $midi->build());
```

```
% php velocity.php
Format: 1, Tracks: 2
```

# Design

| Class | Role |
|---|---|
| `IO_MIDI` | The whole SMF. parse / build / dump of the chunks |
| `IO_MIDI_GM` | GM program name table (`getProgramName()`) |
| `IO_MIDI_SysEx`, `IO_MIDI_SysEx_NSX39` | Dump of SysEx payloads, per vendor (only NSX-39 for now) |
| `IO_Bit` (separate package) | Byte and bit level reading and writing |

- `parse()` stores its result in array properties.
  - `header`: MThd (`Format`, `NumberOfTracks`, `DivisionFlag`, `Division` under `header`)
  - `tracks`: one entry per MTrk, with the event array under `track`
  - `xfinfo`, `xfkaraoke`: the XF chunks XFIH and XFKM
- An event has `DeltaTime`, `EventType` (upper 4 bits of the status), `MIDIChannel` (1 to 16), and the values for its kind
  (`NoteNumber`, `Velocity`, `ControllerType`, `ProgramNumber`, `MetaEventType`, `MetaEventData`, `SystemEx`, ...).
  Keys starting with `_` (`_offset`, `_length`, and `_time`, the time from the start) are informational, added by parse and not used by build.
- `ProgramNumber` is 1 to 128 (the data byte + 1). `NoteNumber` and `ControllerType` are the raw byte values.
- A control change value is stored under `LSB` (controllers 0, 1, 98, 100), `MSB` (99, 101) or `Value` (all others).
- parse expands running status. build writes the status every time by default, and omits repeated ones with `build(array('runningstatus' => true))`.
- build writes the arrays as they are. When you delete events, carry their `DeltaTime` over yourself; when you delete tracks, update `NumberOfTracks` yourself.

# Features

| Feature | Sample (`sample/`) |
|---|---|
| Dump and summary | `mididump.php`, `midiinfo.php`, `midilyric.php` (list or count lyrics) |
| Rebuild | `midiecho.php` (`-r` uses running status) |
| Extract or remap channels | `midigrep.php` (`-c` keeps, `-C` removes), `midireplace.php` (remap like `-c 1=3`) |
| Change program or velocity | `midiprogram.php`, `midiprogramzero.php` (`-p`), `midivelocity.php` (`-v`, `-c`) |
| Delete meta events | `midimetadelete.php` (`-t` selects the type) |
| Insert SysEx | `midisysexadd.php` (`-o` event position, `-t` time) |
| Format conversion | `midiformat.php` (format 1 → 0 only) |

# Known limitations

- An unknown chunk type stops parsing there. The tracks after it are not read.
- On a status 0xF1-0xF6 or 0xF8-0xFE, parse / build print a message and call `exit(0)`.
- The format 1 → 0 conversion of `midiformat.php` keeps only one event per time and channel (chords and the like are lost).
- `-p` of `midiprogram.php` and `midiprogramzero.php` takes 1 to 128. The `-p 0` in their usage example writes an invalid byte.
- With `midisysexadd.php -t` later than the last event, another event's time shifts and the SysEx is inserted after End of Track.

# Test

```
% php -d include_path=.:../IO_Bit tests/run.php
```

IO_Bit is loaded from `vendor/` (after composer install) or include_path.

# Reference

- http://www.omnibase.net/smf/
