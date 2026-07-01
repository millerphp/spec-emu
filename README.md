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
| Display     | Terminal, **truecolor** 24-bit ANSI + Unicode half-blocks (256×96)     |
| Loading     | Tape (`.TAP`/`.TZX`) via the real ROM routines first, then snapshots   |
| Language    | PHP 8.5, with the opcache **JIT** doing the heavy lifting (Article 11)  |

## Requirements

- PHP 8.5+ (`ext-mbstring`); the opcache JIT strongly recommended for speed
- Composer
- A truecolor-capable terminal (iTerm2, kitty, GNOME Terminal, Windows Terminal)
- A 16 KB ZX Spectrum 48K ROM at `roms/48.rom` — see [`roms/README.md`](roms/README.md)

## Quick start

```bash
composer install
composer test                       # run the test suite
./bin/spectrum --demo               # watch the Z80 core run a program
./bin/spectrum --boot               # boot the ROM and show the © 1982 screen
./bin/spectrum --type='P2+2\n'      # type PRINT 2+2 into BASIC -> shows 4
./bin/spectrum --rom=roms/48.rom --info
```

`--boot` renders the screen in truecolor with half-block glyphs (`▀`), which
keep the Spectrum's correct 4:3 aspect (a terminal cell is ~1:2, so one pixel
wide × two tall per cell is square). It auto-fits: the full 256×96 view if the
terminal is big enough, otherwise a 2:1-downsampled 128×48 view. Needs a
**truecolor** terminal.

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
5. The display — screen/attributes/FLASH, truecolor terminal rendering
6. **The keyboard — the 8×5 matrix, raw terminal input** ← *you are here*
7. Booting the ROM — the © 1982 screen, live Sinclair BASIC
8. Beeper & sound
9. Tape I — `.TAP`/`.TZX`, the first game loads
10. Tape II — `SAVE`/`LOAD DATA` read-write, plus `.SNA`/`.Z80` snapshots
11. Performance & the PHP 8.5 JIT
12. Polish & finale — save states, debugger, packaging, a full game demo

## Project layout

```
bin/spectrum              CLI entry point (--demo, --info)
bin/z80test               Z80 conformance-test runner (prelim/zexdoc/zexall)
src/Machine/Spectrum48    Wires the components together; the emulation loop
src/Cpu/Z80               The Z80 CPU core (Articles 2–3)
src/Memory/Memory         The 64 KB flat address space (ROM write-protected)
src/Ula/Ula               ULA: timing, interrupt, contention, IO (Articles 4–8)
src/Video/TerminalRenderer  Truecolor half-block display (Article 5)
src/Io/Keyboard           The 8×5 key matrix (Article 6)
src/Io/KeyboardMap        Host character → Spectrum keypress translation
src/Io/Typist             Types text by driving the matrix over frames
src/Io/RawTerminal        Raw non-blocking terminal input (live loop, Article 7)
tests/                    PHPUnit tests
tests/Support/CpmHarness  Minimal CP/M host for the conformance ROMs
tests/fixtures/z80/       prelim/zexdoc/zexall test programs
```

## License

Emulator source code: [MIT](LICENSE). Bundled ROM image: © Amstrad plc, see
[`ATTRIBUTION.md`](ATTRIBUTION.md).
