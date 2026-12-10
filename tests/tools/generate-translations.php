<?php

// Builds src/translations/en/asset-monitor.php from every translated message in the source.
// Usage, from the plugin folder: php tests/tools/generate-translations.php "$PWD"
$root = $_SERVER['argv'][1] ?? exit("Give the plugin folder.\n");
$literal = "'((?:[^'\\\\]|\\\\.)*)'";
$patterns = [
    'php' => ["/Craft::t\\(\\s*'asset-monitor',\\s*$literal/", "/Translation::prep\\(\\s*'asset-monitor',\\s*$literal/", "/\\\$t\\($literal\\)/"],
    'twig' => ["/$literal\\|t\\('asset-monitor'/"],
    'js' => ["/\\bt\\($literal/"],
];
$messages = [];
$files = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/src")), '/\.(php|twig|js)$/');
foreach ($files as $file) {
    $code = file_get_contents((string)$file);
    foreach ($patterns[pathinfo((string)$file, PATHINFO_EXTENSION)] as $pattern) {
        preg_match_all($pattern, $code, $m);
        foreach ($m[1] as $message) {
            $messages[stripslashes($message)] = true;
        }
    }
}
// Labels translated through variables in templates.
foreach (['Relation fields', 'Field content', 'User photos', 'Templates and source files', 'Website pages', 'Other detectors', 'Current content', 'Draft', 'Revision', 'In the trash', 'High', 'Medium', 'Low', 'Scans', 'Protection', 'Cleanup', 'Restores', 'Permanent deletions', 'Consolidation', 'Unindexed files', 'Exports', 'Backup downloads', 'Settings', 'Snapshots', 'Recovery'] as $label) {
    $messages[$label] = true;
}
unset($messages['asset-monitor']);
ksort($messages, SORT_STRING | SORT_FLAG_CASE);
$out = "<?php\n\n// Source messages for Asset Monitor's control panel. Other languages go in translations/<locale>/asset-monitor.php.\n\nreturn [\n";
foreach (array_keys($messages) as $message) {
    $quoted = "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $message) . "'";
    $out .= "    $quoted => $quoted,\n";
}
$out .= "];\n";
file_put_contents("$root/src/translations/en/asset-monitor.php", $out);
echo count($messages), " messages\n";
