<?php

namespace App\Services\Fides;

final class CallSequence
{
    public function next(): string
    {
        $path = config('fides.sequence_path');
        if (! is_string($path) || ! is_dir(dirname($path))) {
            throw new FidesException('sequence');
        }
        $file = @fopen($path, 'c+b');
        if (! $file) {
            throw new FidesException('sequence');
        }
        try {
            if (! flock($file, LOCK_EX)) {
                throw new FidesException('sequence');
            }
            $previous = stream_get_contents($file);
            if ($previous !== '' && ! preg_match('/^\d{10}$/D', $previous)) {
                throw new FidesException('sequence');
            }
            $next = (int) $previous + 1;
            if ($next > 9999999999) {
                throw new FidesException('sequence');
            }
            $digits = str_pad((string) $next, 10, '0', STR_PAD_LEFT);
            rewind($file);
            if (fwrite($file, $digits) !== 10 || ! fflush($file) || ! fsync($file)) {
                throw new FidesException('sequence');
            }

            // Same TMP + YYYYMMDD + ten digits pattern as the supplied request.
            return 'TMP'.date('Ymd').$digits;
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }
}
