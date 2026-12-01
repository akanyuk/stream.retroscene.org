<?php
$const = array(
        'titlePrefix' => 'DiHalt 2025 Winter',
        'header' => 'DiHalt 2025 Winter',
        'footerText' => 'retroscene team 2014-2026',
        'hlsUrl' => '/hls/main.m3u8',
);

// Editable branding lives in the untracked site-config.php at the repo root.
// The password and other admin keys stay private; only these fields are exposed.
$configFile = __DIR__.'/../site-config.php';
if (is_file($configFile)) {
        $siteConfig = @include $configFile;
        if (is_array($siteConfig)) {
                foreach (array('titlePrefix', 'header', 'footerText') as $key) {
                        if (isset($siteConfig[$key]) && is_string($siteConfig[$key])) {
                                $const[$key] = $siteConfig[$key];
                        }
                }
        }
}

return $const;
