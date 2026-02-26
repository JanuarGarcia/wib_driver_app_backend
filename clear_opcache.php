<?php
// Temporary script to clear PHP opcache
// Run this once: http://localhost/restomulti/clear_opcache.php
// Then delete this file for security

if (function_exists('opcache_reset')) {
    opcache_reset();
    echo "OPcache cleared successfully!<br>";
    echo "You can now delete this file.";
} else {
    echo "OPcache is not enabled or opcache_reset() is not available.";
}
