<?php
if (!defined('RECORDINGS_FUNCTIONS')) {
        http_response_code(404);
        exit;
}

function formatName($file = "") {
        $base = pathinfo($file, PATHINFO_FILENAME);
        $parts = explode('-', $base);

        // Optional prefix before the YYYY-MM-DD-HH-MM[-SS] date/time.
        if (count($parts) > 5 && !preg_match('/^\d{4}$/', $parts[0])) {
                array_shift($parts);
        }

        if (count($parts) < 5) {
                return $base;
        }

        list($y, $mon, $d, $h, $min) = $parts;
        $result = $y.'.'.$mon.'.'.$d.' '.$h.':'.$min;

        if (isset($parts[5])) {
                $result .= ':'.$parts[5];
        }

        return $result;
}
