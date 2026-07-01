# Tapes

Put `.TAP` tape images here and load them:

    ./bin/spectrum --tape=tapes/yourgame.tap

`.TAP` files are not committed (see `.gitignore`) — supply your own.

## Where to get games

Most Spectrum games are still under copyright. **World of Spectrum**
(<https://worldofspectrum.org>) hosts a large archive, including many titles the
rights-holders have made freely available, plus modern homebrew released under
open licences. Use games you own or that are cleared for distribution.

## Loading

`--tape` loads instantly by trapping the ROM's `LD-BYTES` routine (no waiting
for the loading stripes). It drives `LOAD ""`, which loads the first program on
the tape and auto-runs it if the header says so. The authentic pulse-level tape
(with the loading stripes and tape audio) is a planned bonus.
