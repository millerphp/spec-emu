# ROM images

The emulator needs a 16 KB (16384-byte) ZX Spectrum 48K system ROM here.

## Expected file

    roms/48.rom        # 16384 bytes, the Sinclair/Amstrad 48K ROM

The CLI looks for `roms/48.rom` by default. Override with `--rom=/path/to/file`.

## Where to get it

**Amstrad ROM (recommended, maximum compatibility).** Distributed with virtually
every open-source Spectrum emulator (e.g. Fuse, ZEsarUX) under Amstrad's
redistribution permission. See `../ATTRIBUTION.md`. The internal copyright bytes
must not be altered.

**OpenSE BASIC (fully open source, GPLv2).** A legally reverse-engineered
replacement that runs most Spectrum software:
<https://spectrumcomputing.co.uk/entry/27510/ZX-Spectrum/OpenSE_BASIC>

## Verifying the ROM

On load the CLI checks the file is exactly 16384 bytes and prints its SHA-1, so
you can compare against the image your source documents as canonical. Any 16 KB
image is accepted — including OpenSE BASIC — the SHA-1 is informational, not
enforced.

    ./bin/spectrum --rom=roms/48.rom --info

The 48K ROM bundled here is the canonical Fuse image:

    size = 16384 bytes
    sha1 = 5ea7c2b824672e914525d1d5c419d71b84a426a2
    md5  = 4c42a2f075212361c3117015b107ff68

It contains the "© 1982 Sinclair Research Ltd" copyright string, which must be
left intact per Amstrad's redistribution terms (see ../ATTRIBUTION.md).
