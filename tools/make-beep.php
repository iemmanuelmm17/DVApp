<?php
/**
 * Write public/audio/beep.wav: the beep a dictated field promises.
 *
 * Usage:  php tools/make-beep.php [path] [--freq=1000] [--ms=350] [--volume=0.4]
 *
 * NetSapiens plays audio as mono, 8 kHz, 16-bit PCM, so the file it fetches
 * has to be exactly that: everything else is either silence or a rejected
 * file. The tone is short and has a fade at both ends, because a square-edged
 * beep clicks on a phone line.
 *
 * The flow does not need this file by default: gather.beep = 'wait' emits
 * <Wait timeout="1"/>, which the switch plays as its own beep on every line.
 * A recorded one is for an install whose <Wait> is silent:
 *
 *   'gather' => ['beep' => 'wav']      // in config/config.php
 *
 * and the WAV goes out as <Play> with an absolute URL, so
 * audio.wav_base_url (or app.public_base_url) must be set and reachable by
 * NetSapiens Core.
 */
declare(strict_types=1);

$args = array_slice($argv, 1);
$path = __DIR__ . '/../public/audio/beep.wav';
$freq = 1000;
$ms = 350;
$volume = 0.4;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--freq=')) {
        $freq = max(200, min(2000, (int)substr($arg, 7)));
    } elseif (str_starts_with($arg, '--ms=')) {
        $ms = max(50, min(2000, (int)substr($arg, 5)));
    } elseif (str_starts_with($arg, '--volume=')) {
        $volume = max(0.05, min(0.9, (float)substr($arg, 9)));
    } else {
        $path = $arg;
    }
}

$rate = 8000;
$samples = (int)round($rate * $ms / 1000);
$fade = (int)max(1, round($rate * 0.005)); // 5 ms
$peak = 32767 * $volume;

$frames = '';
for ($i = 0; $i < $samples; $i++) {
    $env = min(1.0, $i / $fade, ($samples - $i) / $fade);
    $value = (int)round($peak * $env * sin(2 * M_PI * $freq * $i / $rate));
    $frames .= pack('v', $value & 0xFFFF); // little-endian signed 16-bit
}

$header = 'RIFF'
    . pack('V', 36 + strlen($frames))
    . 'WAVEfmt '
    . pack('V', 16)        // fmt chunk size
    . pack('v', 1)         // PCM
    . pack('v', 1)         // mono
    . pack('V', $rate)
    . pack('V', $rate * 2) // byte rate
    . pack('v', 2)         // block align
    . pack('v', 16)        // bits per sample
    . 'data'
    . pack('V', strlen($frames));

$dir = dirname($path);
if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
    fwrite(STDERR, 'Cannot create ' . $dir . PHP_EOL);
    exit(1);
}
if (file_put_contents($path, $header . $frames) === false) {
    fwrite(STDERR, 'Cannot write ' . $path . PHP_EOL);
    exit(1);
}

printf(
    "%s written: %d Hz, %d ms, %s bytes, mono 16-bit PCM 8 kHz\n",
    $path,
    $freq,
    $ms,
    number_format(filesize($path))
);
