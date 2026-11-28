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

Run the samples from the top of the project where you installed it with Composer (IO_Bit is loaded from `vendor/autoload.php` in the current directory).

# Usage

- mididump.php (structure dump. `-h` adds a hex dump, `-v` internal values, `-m` measure separators)

```
% php vendor/yoya/io_midi/sample/mididump.php -f test.mid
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
% php vendor/yoya/io_midi/sample/midiinfo.php -f test.mid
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
% php vendor/yoya/io_midi/sample/midigrep.php -f test.mid -c 2 > ch2.mid
```

- Using it from PHP (set the velocity of every Note On to 100)

```php
<?php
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
  - `unknown_chunks`: chunks of unknown type (`type` and the raw data `unknown`). parse skips them and goes on; build writes them back before the same track as in the input
- An event has `DeltaTime`, `EventType` (upper 4 bits of the status), `MIDIChannel` (1 to 16), and the values for its kind
  (`NoteNumber`, `Velocity`, `ControllerType`, `ProgramNumber`, `MetaEventType`, `MetaEventData`, `SystemEx`, ...).
  Keys starting with `_` (`_offset`, `_length`, and `_time`, the time from the start) are informational, added by parse and not used by build.
- `ProgramNumber` is 1 to 128 (the data byte + 1). `NoteNumber` and `ControllerType` are the raw byte values.
- A control change value is stored under `LSB` (controllers 0, 1, 98, 100), `MSB` (99, 101) or `Value` (all others). The values of 0 (Bank Select) and 1 (Modulation) are actually MSB, but the key stays `LSB` for compatibility.
- parse expands running status. Meta events and SysEx do not become the running status; a data byte after them is read with the status of the last channel message. build writes the status every time by default, and omits repeated ones with `build(array('runningstatus' => true))`.
- On invalid data (running status with no previous status, a status 0xF1-0xF6 or 0xF8-0xFE, ...), parse / build throw an Exception. The samples print the message to STDERR and exit with status 1.
- build writes the arrays as they are. When you delete events, carry their `DeltaTime` over yourself; when you delete tracks, update `NumberOfTracks` yourself.

# Features

| Feature | Sample (`sample/`) |
|---|---|
| Dump and summary | `mididump.php`, `midiinfo.php`, `midilyric.php` (list or count lyrics) |
| Rebuild | `midiecho.php` (`-r` uses running status) |
| Extract or remap channels | `midigrep.php` (`-c` keeps, `-C` removes), `midireplace.php` (remap like `-c 1=3`) |
| Change program or velocity | `midiprogram.php`, `midiprogramzero.php` (`-p` takes the data byte, 0 to 127), `midivelocity.php` (`-v`, `-c`) |
| Delete meta events | `midimetadelete.php` (`-t` selects the type) |
| Insert SysEx | `midisysexadd.php` (`-o` event position, `-t` time) |
| Format conversion | `midiformat.php` (`-v 0`: format 1 → 0. Merges all tracks in time order, with one End of Track at the end. `-v 1`: format 0 → 1. Splits into a conductor track of meta events and SysEx, and one track per channel) |

# Test

```
% php -d include_path=.:../IO_Bit tests/run.php
```

IO_Bit is loaded from `vendor/` (after composer install) or include_path.

# Reference

- http://www.omnibase.net/smf/

## Use of IO_Bit

Chunk identifiers are read as byte strings, and the fixed-width integers in the headers are read with `getUI16BE()` and similar methods.

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
