# Tapes

Put `.TAP` tape images here and load them:

    ./bin/spectrum --tape=tapes/yourgame.tap

Your own `.TAP` files are not committed (see `.gitignore`) — supply your own.

## Bundled demo game: GLAZX

`glazx48.tap` is included so you can see (and hear) the whole stack running a
real game. **GLAZX** is a small arcade game by **Eugeny Novikov**, released
under the **MIT License** (© 2019) — see `glazx48.LICENSE.txt` and the source at
<https://github.com/EugenyN/GLAZX>. It is bundled here under that permission and
is **not** covered by this project's own MIT license.

    ./bin/spectrum --tape=tapes/glazx48.tap                 # load it, show the screen
    ./bin/spectrum --tape=tapes/glazx48.tap --record=g.wav  # + capture its beeper sound to a WAV (and play it)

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
