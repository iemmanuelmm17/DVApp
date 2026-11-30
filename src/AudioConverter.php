<?php
/**
 * WAV upload converter — NetSapiens <Play> format:
 * mono (1 channel), 8000 Hz, 16-bit.
 * Encoding: pcm_s16le (16-bit PCM, default) or pcm_mulaw (PCMU) /
 * pcm_alaw (PCMA) when ffmpeg is available.
 *
 * Strategy: ffmpeg first (handles any input + mu-law/alaw). Fallback:
 * pure-PHP resampler for 16-bit PCM WAV input (most common case).
 */

declare(strict_types=1);

final class AudioConverter
{
    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * Convert $inputPath to $outputPath.
     * @return array{ok:bool,message:string,method:string}
     */
    public function convert(string $inputPath, string $outputPath): array
    {
        if (!is_file($inputPath)) {
            return ['ok' => false, 'message' => 'Input file not found.', 'method' => 'none'];
        }
        $encoding = (string)$this->config->get('audio.target_encoding', 'pcm_s16le');
        $rate = (int)$this->config->get('audio.target_sample_rate', 8000);
        $channels = (int)$this->config->get('audio.target_channels', 1);

        $ffmpeg = $this->findFfmpeg();
        if ($ffmpeg !== null) {
            $result = $this->convertWithFfmpeg($ffmpeg, $inputPath, $outputPath, $encoding, $rate, $channels);
            if ($result['ok']) {
                return $result;
            }
            // Fall through to pure-PHP for pcm_s16le; otherwise report ffmpeg error.
            if ($encoding !== 'pcm_s16le') {
                return $result;
            }
        }

        if ($encoding !== 'pcm_s16le') {
            return ['ok' => false, 'message' => 'Encoding "' . $encoding . '" needs ffmpeg. Install ffmpeg and set audio.ffmpeg_path in config/config.php.', 'method' => 'none'];
        }
        return $this->convertPurePhp($inputPath, $outputPath, $rate, $channels);
    }

    private function findFfmpeg(): ?string
    {
        $configured = trim((string)$this->config->get('audio.ffmpeg_path', ''));
        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }
        // Auto-detect on PATH (Windows: ffmpeg.exe).
        $which = PHP_OS_FAMILY === 'Windows' ? 'where ffmpeg 2>nul' : 'command -v ffmpeg 2>/dev/null';
        $out = @shell_exec($which);
        if (is_string($out) && trim($out) !== '') {
            $first = explode("\n", trim($out))[0];
            $first = trim($first);
            if (is_file($first)) {
                return $first;
            }
        }
        return null;
    }

    /** @return array{ok:bool,message:string,method:string} */
    private function convertWithFfmpeg(string $ffmpeg, string $input, string $output, string $encoding, int $rate, int $channels): array
    {
        $cmd = sprintf(
            '%s -y -v error -i %s -ar %d -ac %d -c:a %s %s 2>&1',
            escapeshellarg($ffmpeg),
            escapeshellarg($input),
            $rate,
            $channels,
            escapeshellarg($encoding),
            escapeshellarg($output)
        );
        $out = @shell_exec($cmd);
        if (is_file($output) && (int)@filesize($output) > 44) {
            return ['ok' => true, 'message' => 'Converted with ffmpeg (' . $encoding . ', ' . $rate . ' Hz, ' . $channels . ' channel).', 'method' => 'ffmpeg'];
        }
        return ['ok' => false, 'message' => 'ffmpeg failed: ' . trim((string)$out), 'method' => 'ffmpeg'];
    }

    /** @return array{ok:bool,message:string,method:string} */
    private function convertPurePhp(string $input, string $output, int $targetRate, int $targetChannels): array
    {
        $data = @file_get_contents($input);
        if ($data === false || strlen($data) < 44) {
            return ['ok' => false, 'message' => 'Not a valid WAV file.', 'method' => 'php'];
        }
        if (substr($data, 0, 4) !== 'RIFF' || substr($data, 8, 4) !== 'WAVE') {
            return ['ok' => false, 'message' => 'Not a WAV file (missing RIFF/WAVE header). Upload a .wav file.', 'method' => 'php'];
        }
        // Parse chunks to find fmt + data (handles extra chunks like LIST/fact).
        $fmt = null;
        $pcm = null;
        $offset = 12;
        $len = strlen($data);
        while ($offset + 8 <= $len) {
            $id = substr($data, $offset, 4);
            $size = unpack('V', substr($data, $offset + 4, 4))[1];
            $chunkStart = $offset + 8;
            if ($id === 'fmt ' && $chunkStart + 16 <= $len) {
                $fmt = unpack('vaudioFormat/vchannels/VsampleRate/VbyteRate/vblockAlign/vbitsPerSample', substr($data, $chunkStart, 16));
            } elseif ($id === 'data') {
                $pcm = substr($data, $chunkStart, $size);
                break;
            }
            $offset = $chunkStart + $size + ($size % 2);
        }
        if (!is_array($fmt) || !is_string($pcm)) {
            return ['ok' => false, 'message' => 'Could not parse WAV chunks. Try a standard WAV export.', 'method' => 'php'];
        }
        if ((int)$fmt['audioFormat'] !== 1 || (int)$fmt['bitsPerSample'] !== 16) {
            return ['ok' => false, 'message' => 'Only 16-bit PCM WAV is supported without ffmpeg (got format ' . (int)$fmt['audioFormat'] . ', ' . (int)$fmt['bitsPerSample'] . '-bit). Install ffmpeg for other formats.', 'method' => 'php'];
        }
        $inRate = (int)$fmt['sampleRate'];
        $inChannels = (int)$fmt['channels'];
        if ($inRate <= 0 || $inChannels <= 0) {
            return ['ok' => false, 'message' => 'Invalid WAV header.', 'method' => 'php'];
        }
        $frameSize = 2 * $inChannels;
        $inFrames = intdiv(strlen($pcm), $frameSize);
        if ($inFrames <= 0) {
            return ['ok' => false, 'message' => 'WAV has no audio data.', 'method' => 'php'];
        }
        // Decode to mono float [-1, 1].
        $mono = [];
        for ($i = 0; $i < $inFrames; $i++) {
            $sum = 0.0;
            for ($c = 0; $c < $inChannels; $c++) {
                $sample = unpack('s', substr($pcm, $i * $frameSize + $c * 2, 2))[1];
                $sum += $sample / 32768.0;
            }
            $mono[] = $sum / $inChannels;
        }
        // Resample to target rate (linear interpolation).
        $outFrames = (int)round($inFrames * $targetRate / $inRate);
        $outPcm = '';
        for ($i = 0; $i < $outFrames; $i++) {
            $pos = $i * $inRate / $targetRate;
            $idx = (int)floor($pos);
            $frac = $pos - $idx;
            $a = $mono[$idx] ?? 0.0;
            $b = $mono[$idx + 1] ?? $a;
            $value = $a + ($b - $a) * $frac;
            $value = max(-1.0, min(1.0, $value));
            $outPcm .= pack('s', (int)round($value * 32767));
        }
        // Write 16-bit PCM WAV.
        $dataSize = strlen($outPcm);
        $header = 'RIFF' . pack('V', 36 + $dataSize) . 'WAVE'
            . 'fmt ' . pack('V', 16)
            . pack('v', 1) . pack('v', $targetChannels)
            . pack('V', $targetRate) . pack('V', $targetRate * $targetChannels * 2)
            . pack('v', $targetChannels * 2) . pack('v', 16)
            . 'data' . pack('V', $dataSize);
        if (@file_put_contents($output, $header . $outPcm) === false) {
            return ['ok' => false, 'message' => 'Could not write converted file.', 'method' => 'php'];
        }
        return ['ok' => true, 'message' => 'Converted to ' . $targetRate . ' Hz, ' . $targetChannels . ' channel, 16-bit PCM WAV.', 'method' => 'php'];
    }

    /** Safe filename for an uploaded WAV (keeps .wav extension). */
    public static function safeWavName(string $original): string
    {
        $base = pathinfo($original, PATHINFO_FILENAME);
        $base = preg_replace('/[^A-Za-z0-9_\-]+/', '_', $base) ?? 'audio';
        $base = trim($base, '_');
        if ($base === '') {
            $base = 'audio';
        }
        return $base . '.wav';
    }
}
