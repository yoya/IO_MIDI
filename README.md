IO_MIDI
=======

English version: [README.en.md](README.en.md)

SMF (Standard MIDI File) を解釈・編集する為の PHP ライブラリです。IO_Bit が必要です。
トラックのイベント列を配列に読み込み (parse)、ダンプし (dump)、配列から SMF を作り直し (build) ます。
YAMAHA の XF 拡張チャンク (XFIH, XFKM) も読み書きします。
利用に制限はかけません。コピーも改変もご自由にどうぞ。MIT ライセンスにしました。
自分の環境だと動かないとか、機能が欲しいとかいった要望があれば連絡下さい。

# License

MIT License

# Install

```
% composer require yoya/io_midi
```

サンプルは、Composer で入れたプロジェクトのトップで動かして下さい (IO_Bit をカレントディレクトリの `vendor/autoload.php` から読みます)。

# Usage

- mididump.php (構造のダンプ。`-h` で 16 進ダンプ、`-v` で内部の値、`-m` で小節の区切りも表示)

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

- midiinfo.php (チャンネルごとの音色・ノート数・音域などの要約)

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

- midigrep.php (指定したチャンネルのイベントだけを残す)

```
% php vendor/yoya/io_midi/sample/midigrep.php -f test.mid -c 2 > ch2.mid
```

- PHP から使う例 (Note On のベロシティを全部 100 にする)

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

# 設計概要

| クラス | 役割 |
|---|---|
| `IO_MIDI` | SMF 全体。チャンクの parse / build / dump |
| `IO_MIDI_GM` | GM の音色名の表 (`getProgramName()`) |
| `IO_MIDI_SysEx`, `IO_MIDI_SysEx_NSX39` | SysEx の中身のダンプ (メーカーごと。今は NSX-39 のみ) |
| `IO_Bit` (別パッケージ) | バイト・ビット単位の読み書き |

- `parse()` の結果は配列のプロパティに入ります。
  - `header`: MThd (`header` の下に `Format`, `NumberOfTracks`, `DivisionFlag`, `Division`)
  - `tracks`: MTrk ごとに、`track` の下にイベントの配列
  - `xfinfo`, `xfkaraoke`: XF の XFIH, XFKM チャンク
  - `unknown_chunks`: 知らない種類のチャンク (`type` と中身の `unknown`)。parse は読み飛ばして先へ進み、build は元と同じトラックの前に書き戻します
- イベントは `DeltaTime`, `EventType` (ステータスの上位 4 ビット), `MIDIChannel` (1 から 16) と、種類ごとの値
  (`NoteNumber`, `Velocity`, `ControllerType`, `ProgramNumber`, `MetaEventType`, `MetaEventData`, `SystemEx` など) を持ちます。
  `_` で始まるキー (`_offset`, `_length`, 先頭からの時間 `_time`) は parse が付ける参考情報で、build では使いません。
- `ProgramNumber` は 1 から 128 (データのバイト値 + 1) です。`NoteNumber` や `ControllerType` はバイト値のままです。
- コントロールチェンジの値は、コントローラ番号によって `LSB` (0, 1, 98, 100)、`MSB` (99, 101)、`Value` (それ以外) のどれかのキーに入ります。0 (Bank Select) と 1 (Modulation) の値は本当は MSB ですが、互換のためキーは `LSB` のままです。
- ランニングステータスは parse で展開します。メタイベントと SysEx はランニングステータスにならず、その後のデータバイトは直前のチャンネルメッセージのステータスで読みます。build は既定で毎回ステータスを書き、`build(array('runningstatus' => true))` で省略します。
- 不正なデータ (前にステータスの無いランニングステータス、0xF1〜0xF6, 0xF8〜0xFE のステータスなど) では、parse / build が Exception を投げます。サンプルはメッセージを STDERR に出し、終了コード 1 で終わります。
- build は配列をそのまま書くだけです。イベントを消したときの `DeltaTime` の繰り越しや、トラックを消したときの `NumberOfTracks` は、呼び出し側で直します。

# 機能

| 機能 | サンプル (`sample/`) |
|---|---|
| ダンプ・要約 | `mididump.php`, `midiinfo.php`, `midilyric.php` (歌詞の一覧・数) |
| 作り直し | `midiecho.php` (`-r` でランニングステータスを使う) |
| チャンネルの抜き出し・付け替え | `midigrep.php` (`-c` で残す、`-C` で消す)、`midireplace.php` (`-c 1=3` のように付け替え) |
| 音色・ベロシティの変更 | `midiprogram.php`, `midiprogramzero.php` (`-p` は 0 から 127 のデータバイトの値)、`midivelocity.php` (`-v`, `-c`) |
| メタイベントの削除 | `midimetadelete.php` (`-t` で種類を指定) |
| SysEx の挿入 | `midisysexadd.php` (`-o` でイベント位置、`-t` で時間を指定) |
| フォーマット変換 | `midiformat.php` (`-v 0`: format 1 → 0。全トラックを時刻順に合わせ、End of Track は最後に 1 つ。`-v 1`: format 0 → 1。メタイベントと SysEx のコンダクタートラックと、チャンネルごとのトラックに分ける) |

# Test

```
% php -d include_path=.:../IO_Bit tests/run.php
```

IO_Bit は `vendor/` (composer install した場合) か include_path から読みます。

# Reference

- http://www.omnibase.net/smf/

## IO_Bit の利用箇所

チャンク識別子はバイト列として読み、ヘッダ内の固定幅の整数は `getUI16BE()` などで読み取ります。

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
