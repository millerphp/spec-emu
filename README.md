# ZX Spectrum 48K emulator, in PHP 8.5

A cycle-exact ZX Spectrum 48K emulator written in modern PHP, runnable entirely
in your terminal — it boots the real Sinclair ROM, runs Sinclair BASIC (with
`SAVE`/`LOAD DATA` read-write), and plays games loaded from tape and snapshots.

This is the companion repository to a 12-part **php[architect]** article series.
Each article corresponds to a tagged commit, so you can check out the code as it
stood at the end of any article.

## Design choices

| Area        | Choice                                                                 |
|-------------|------------------------------------------------------------------------|
| BASIC       | Runs the genuine Amstrad 48K ROM — no reimplementation (see below)     |
| Accuracy    | **Cycle-exact**: contended memory, floating bus, T-state-accurate ULA  |
| Display     | Terminal, **256-colour** ANSI + Unicode half-blocks (auto-fit)         |
| Loading     | Tape (`.TAP`/`.TZX`) via the real ROM routines first, then snapshots   |
| Language    | PHP 8.5, with the opcache **JIT** doing the heavy lifting (Article 11)  |

## Requirements

- PHP 8.5+ (`ext-mbstring`); the opcache JIT strongly recommended for speed
- Composer
- A 256-colour terminal (essentially all of them, tmux/screen included)
- A 16 KB ZX Spectrum 48K ROM at `roms/48.rom` — see [`roms/README.md`](roms/README.md)

## Quick start

```bash
composer install
composer test                       # run the test suite
./bin/spectrum --run                # LIVE interactive Spectrum — type BASIC, with sound! (Ctrl-C quits)
./bin/spectrum --play=tapes/glazx48.tap  # PLAY the bundled game live in the terminal: graphics + beeper + keys
./bin/spectrum-web --game=tapes/glazx48.tap  # PLAY in your BROWSER: pixel-perfect canvas + Web Audio + real key up/down
./bin/spectrum --type='P2+2\n'      # scripted: type PRINT 2+2 -> shows 4
./bin/spectrum --beep               # play a beeper tone (saves + plays a WAV)
./bin/spectrum --tape=tapes/glazx48.tap --record=glazx.wav  # run the bundled game + hear it!
./bin/spectrum --tape=game.tap      # load a .TAP tape via LOAD "" and show it
./bin/spectrum --snapshot=game.sna  # load a .SNA snapshot (instant game state)
./bin/spectrum --boot               # boot and show the © 1982 screen once
./bin/spectrum --demo               # watch the Z80 core run a program (no ROM)
./bin/spectrum --debug              # disassemble + trace a program (the debugger)
```

`--run` renders BASIC as a crisp **32×24 grid of real characters** (each 8×8
cell is matched back to a font glyph), so it stays readable in any terminal —
unlike the pixel view, which is only legible in a very large window. Use the
**JIT** for full speed:
`php -d opcache.enable_cli=1 -d opcache.jit=tracing bin/spectrum --run`.

`--boot` renders the screen in 256-colour ANSI with half-block glyphs (`▀`),
which keep the Spectrum's correct 4:3 aspect (a terminal cell is ~1:2, so one
pixel wide × two tall per cell is square). It auto-fits: the full 256×96 view if
the terminal is big enough, otherwise a 2:1-downsampled 128×48 view. The
Spectrum's 15 colours land exactly on the xterm-256 palette, so the colours are
pixel-accurate and work in tmux/screen.

## Verifying the CPU

The Z80 core is checked against the classic Frank Cringle conformance programs
(bundled in `tests/fixtures/z80/`). `prelim.com` runs inside the normal test
suite; the exhaustive exercisers run for a few minutes, so they have their own
runner (use the JIT — it is ~10× faster):

```bash
php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=256M \
    bin/z80test zexdoc          # documented flags
# ... zexall  also checks the undocumented flag bits
```

Each instruction group prints `OK` (or `ERROR`) as it is verified.

## Performance

The core is written for clarity, but it comfortably beats the real machine.
`composer bench` runs a representative instruction mix flat-out (with the JIT);
`bin/bench` runs it without. On a quiet machine (best of five):

| Mode    | Speed              | vs the 3.5 MHz Spectrum |
|---------|--------------------|-------------------------|
| no JIT  | ~13 M T-states/s   | ~3.9×                   |
| JIT     | ~45 M T-states/s   | ~12.9×                  |

So the **PHP 8.5 JIT is worth ~3× for free**, and even without it we run several
times faster than the original — games are comfortably playable. (Benchmark on
an *idle* machine; other load skews the numbers heavily.)

Two things measured rather than assumed: a packed-string memory was ~15%
*slower* than the `SplFixedArray` (the `ord`/`chr` overhead), and hand
micro-optimisations were lost in run-to-run noise. The JIT is the real lever.

## ROM copyright

The bundled ROM is © Amstrad plc, redistributed under their long-standing
permission and **not** covered by this project's MIT license. Please read
[`ATTRIBUTION.md`](ATTRIBUTION.md). A fully open-source alternative (OpenSE
BASIC) is documented there and in `roms/README.md`.

## The series roadmap

1. Architecture & scaffolding
2. Z80 core I — fetch-decode-execute, T-state accounting
3. Z80 core II — full opcode set, conformance-tested
4. Memory & the ULA — contended memory, the 50 Hz interrupt
5. The display — screen/attributes/FLASH, 256-colour terminal rendering
6. The keyboard — the 8×5 matrix, raw terminal input
7. Booting the ROM — the © 1982 screen, live Sinclair BASIC
8. Beeper & sound
9. Tape I — `.TAP` loading (instant trap), the first game loads
10. Tape II — `SAVE`/`LOAD` read-write, plus `.SNA` snapshots
11. Performance & the PHP 8.5 JIT
12. **Polish & finale — save states, a disassembler/debugger, wrap-up** ← *done!*

**The 12-part series is complete** — from an empty directory to a cycle-exact
ZX Spectrum that boots the real ROM, runs BASIC and games in the terminal,
saves/loads, and disassembles itself. Bonus articles beyond this cover the
authentic pulse-level tape, 128K/AY sound, and more.

## Project layout

```
bin/spectrum              CLI entry point (--run, --play, --tape, --boot, --debug, …)
bin/spectrum-web          Browser harness: WebSocket server streaming to web/index.html
bin/z80test               Z80 conformance-test runner (prelim/zexdoc/zexall)
src/Machine/Spectrum48    Wires the components together; the emulation loop
src/Cpu/Z80               The Z80 CPU core (Articles 2–3)
src/Memory/Memory         The 64 KB flat address space (ROM write-protected)
src/Ula/Ula               ULA: timing, interrupt, contention, IO (Articles 4–8)
src/Video/TerminalRenderer  256-colour half-block pixel display (--boot; games)
src/Video/TextRenderer    Scrapes the 32×24 char grid back to readable text (--run)
src/Io/Keyboard           The 8×5 key matrix (Article 6)
src/Io/KeyboardMap        Host character → Spectrum keypress translation
src/Io/Typist             Types text by driving the matrix over frames
src/Io/RawTerminal        Raw non-blocking terminal input
src/Io/InputPump          Per-frame live keystroke → matrix state machine
src/Io/Console            The live loop: keys in, screen out, real-time audio
src/Sound/Beeper          Captures the port-0xFE speaker bit → PCM (Article 8)
src/Sound/WavWriter       Writes PCM to a WAV file
src/Sound/AudioPlayer     Streams PCM to the system audio in real time (pw-cat/paplay/aplay)
src/Tape/TapeDeck         Parses a .TAP into blocks (Article 9)
src/Tape/TapeLoader       Instant load by trapping the ROM's LD-BYTES
src/Tape/TapeWriter       Builds .TAP bytes
src/Tape/TapeSaver        Instant SAVE by trapping the ROM's SA-BYTES (Article 10)
src/Tape/TapeRecorder     Collects SAVEd blocks → a .TAP
src/Snapshot/SnaSnapshot  Load/save .SNA (48K) instant machine state
bin/bench                 CPU speed benchmark vs a real Spectrum (Article 11)
src/Debug/Disassembler    Z80 disassembler — bytes to mnemonics (Article 12)
src/Debug/Debugger        Trace execution with disassembly + register state
src/Web/WebSocketServer   Minimal RFC 6455 server (handshake + serves the page)
src/Web/WebSocketConnection  Hand-rolled frame codec (mask/unmask, buffered reads)
src/Web/BrowserKeymap     Browser KeyboardEvent.code → Spectrum key matrix labels
web/index.html            Browser client: canvas video + Web Audio + key events
tests/                    PHPUnit tests
tests/Support/CpmHarness  Minimal CP/M host for the conformance ROMs
tests/fixtures/z80/       prelim/zexdoc/zexall test programs
```

## License

Emulator source code: [MIT](LICENSE). Bundled ROM image: © Amstrad plc, see
[`ATTRIBUTION.md`](ATTRIBUTION.md).
