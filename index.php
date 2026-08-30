<?php
// Points to /data/opml relative to /opml-catalog/
$baseDir = dirname(__DIR__) . '/data/opml/';
$appPath = '/opml-catalog';
$siteUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'];

/**
 * Path traversal & extension verification.
 */
function isValidOpmlFile(string $filePath, string $baseDir): bool {
    $realBase = realpath($baseDir);
    $realPath = realpath($filePath);

    if ($realPath === false || $realBase === false) return false;
    if (strpos($realPath, $realBase) !== 0) return false;
    return strtolower(pathinfo($realPath, PATHINFO_EXTENSION)) === 'opml';
}

function getOpmlFiles(string $dir): array {
    $opmlFiles = [];
    if (!is_dir($dir)) return $opmlFiles;

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'opml') {
            $opmlFiles[] = $file->getPathname();
        }
    }
    sort($opmlFiles);
    return $opmlFiles;
}

/**
 * Gets relative path without the .opml extension for clean URLs.
 */
function getCleanSlug(string $filePath, string $baseDir): string {
    $realBase = realpath($baseDir);
    $realPath = realpath($filePath);
    $rel = ltrim(str_replace($realBase, '', $realPath), '/\\');
    return preg_replace('/\.opml$/i', '', str_replace('\\', '/', $rel));
}

$allFiles = getOpmlFiles($baseDir);

// -----------------------------------------------------------------------------
// ROUTE: Secure OPML Download
// -----------------------------------------------------------------------------
if (isset($_GET['download'])) {
    $requestedSlug = $_GET['download'];
    $requestedFile = $baseDir . ltrim($requestedSlug, '/\\') . '.opml';

    if (isValidOpmlFile($requestedFile, $baseDir)) {
        header('Content-Type: application/xml');
        header('Content-Disposition: attachment; filename="' . basename($requestedFile) . '"');
        header('Content-Length: ' . filesize($requestedFile));
        readfile($requestedFile);
        exit;
    } else {
        http_response_code(404);
        die('File not found.');
    }
}

// -----------------------------------------------------------------------------
// ROUTE: Parser & View Router
// -----------------------------------------------------------------------------
function renderOpmlOutline(SimpleXMLElement $element): string {
    $html = '<ul>';
    foreach ($element->outline as $outline) {
        $text = htmlspecialchars((string)($outline['text'] ?? $outline['title'] ?? 'Untitled'));
        $xmlUrl = (string)$outline['xmlUrl'];
        $htmlUrl = (string)$outline['htmlUrl'];

        $html .= '<li class="outline-node">';
        if (!empty($xmlUrl)) {
            $html .= '<span class="node-title">' . $text . '</span>';
            $html .= ' <a href="' . htmlspecialchars($xmlUrl) . '" class="rss-link" target="_blank" rel="noopener">RSS Feed</a>';
            if (!empty($htmlUrl)) {
                $html .= ' <a href="' . htmlspecialchars($htmlUrl) . '" class="site-link" target="_blank" rel="noopener">Website</a>';
            }
        } elseif (!empty($htmlUrl)) {
            $html .= '<a href="' . htmlspecialchars($htmlUrl) . '" class="site-link" target="_blank" rel="noopener">' . $text . '</a>';
        } else {
            $html .= '<span class="node-text">' . $text . '</span>';
        }

        if (isset($outline->outline)) {
            $html .= renderOpmlOutline($outline);
        }
        $html .= '</li>';
    }
    $html .= '</ul>';
    return $html;
}

$currentView = 'index';
$activeSlug = $_GET['file'] ?? null;
$xmlData = null;
$opmlTitle = '';
$metaDesc = 'Browse our curated collection of OPML RSS feed directories and podcast outlines.';

if ($activeSlug) {
    $activeFileAbsPath = $baseDir . ltrim($activeSlug, '/\\') . '.opml';
    if (isValidOpmlFile($activeFileAbsPath, $baseDir)) {
        $xml = @simplexml_load_file($activeFileAbsPath);
        if ($xml !== false) {
            $currentView = 'detail';
            $xmlData = $xml;
            $opmlTitle = (string)($xml->head->title ?? basename($activeFileAbsPath));
            
            $entryCount = count($xml->xpath('//outline[@xmlUrl]'));
            $metaDesc = "Explore {$opmlTitle}. Includes {$entryCount} podcast feeds and website subscriptions available for outline browsing and OPML download.";
        }
    }
}

$canonicalUrl = $currentView === 'detail' 
    ? $siteUrl . $appPath . '/view/' . htmlspecialchars($activeSlug) . '/' 
    : $siteUrl . $appPath . '/';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <!-- SEO Meta -->
    <title><?= $currentView === 'detail' ? htmlspecialchars($opmlTitle) . ' | OPML Directory' : 'OPML Feed Directory & Outlines' ?></title>
    <meta name="description" content="<?= htmlspecialchars($metaDesc) ?>">
    <link rel="canonical" href="<?= $canonicalUrl ?>">
    
    <!-- OpenGraph -->
    <meta property="og:title" content="<?= $currentView === 'detail' ? htmlspecialchars($opmlTitle) : 'OPML Feed Directory' ?>">
    <meta property="og:description" content="<?= htmlspecialchars($metaDesc) ?>">
    <meta property="og:type" content="website">
    <meta property="og:url" content="<?= $canonicalUrl ?>">

    <style>
        :root {
            --bg-color: #f4f6f8;
            --card-bg: #ffffff;
            --text-color: #212529;
            --border-color: #e3e8ee;
            --primary-color: #0066cc;
            --rss-color: #e65c00;
            --muted-color: #6c757d;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background-color: var(--bg-color);
            color: var(--text-color);
            line-height: 1.6;
            margin: 0;
            padding: 2rem 1rem;
        }

        .container { max-width: 900px; margin: 0 auto; }
        .nav-bar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; }
        .back-link { text-decoration: none; color: var(--primary-color); font-weight: 600; }
        .back-link:hover { text-decoration: underline; }
        h1 { margin: 0 0 1rem 0; font-size: 1.8rem; color: #111; }

        .search-box {
            width: 100%; padding: 0.75rem 1rem; font-size: 1rem;
            border: 1px solid var(--border-color); border-radius: 6px;
            margin-bottom: 1.5rem; box-sizing: border-box;
        }

        .main-card {
            background: var(--card-bg); border-radius: 8px;
            border: 1px solid var(--border-color);
            box-shadow: 0 4px 6px rgba(0,0,0,0.03); padding: 1.5rem;
        }

        .file-list { list-style: none; padding: 0; margin: 0; }
        .file-item { display: flex; justify-content: space-between; align-items: center; padding: 0.85rem 0; border-bottom: 1px solid var(--border-color); }
        .file-item:last-child { border-bottom: none; }
        .file-info { display: flex; flex-direction: column; }
        .file-link { text-decoration: none; color: var(--primary-color); font-size: 1.1rem; font-weight: 600; }
        .file-link:hover { text-decoration: underline; }
        .folder-badge { font-size: 0.75rem; color: var(--muted-color); text-transform: uppercase; font-weight: bold; margin-bottom: 2px; }

        .download-btn {
            background-color: var(--primary-color); color: #fff; text-decoration: none;
            padding: 0.4rem 0.86rem; border-radius: 4px; font-size: 0.85rem; font-weight: 600;
        }
        .download-btn:hover { opacity: 0.85; }

        ul { list-style-type: none; padding-left: 1.25rem; margin: 0.5rem 0; }
        .opml-content > ul { padding-left: 0; }
        li.outline-node { margin: 0.4rem 0; }
        .node-title { font-weight: 600; }
        .site-link { color: var(--primary-color); text-decoration: none; }
        .site-link:hover { text-decoration: underline; }
        .rss-link {
            color: var(--rss-color); text-decoration: none; font-size: 0.75rem;
            font-weight: bold; border: 1px solid var(--rss-color);
            padding: 1px 5px; border-radius: 3px; margin-left: 5px; text-transform: uppercase;
        }
        .rss-link:hover { background-color: var(--rss-color); color: #fff; }
        .no-files { text-align: center; padding: 2rem; color: var(--muted-color); }
    </style>
</head>
<body>

<div class="container">

    <?php if ($currentView === 'detail'): ?>
        <!-- DETAIL VIEW -->
        <?php $subfolder = dirname($activeSlug); ?>
        <div class="nav-bar">
            <a href="<?= $appPath ?>/" class="back-link">← Back to OPML Directory</a>
            <a href="<?= $appPath ?>/download/<?= htmlspecialchars($activeSlug) ?>/" class="download-btn">Download OPML File</a>
        </div>

        <div class="main-card">
            <?php if ($subfolder !== '.' && !empty($subfolder)): ?>
                <div class="folder-badge">📂 <?= htmlspecialchars(str_replace('\\', '/', $subfolder)) ?></div>
            <?php endif; ?>

            <h1><?= htmlspecialchars($opmlTitle) ?></h1>

            <div class="opml-content">
                <?php 
                if (isset($xmlData->body)) {
                    echo renderOpmlOutline($xmlData->body); 
                }
                ?>
            </div>
        </div>

    <?php else: ?>
        <!-- INDEX VIEW -->
        <h1>OPML File Directory</h1>

        <input type="text" id="searchInput" class="search-box" placeholder="Search OPML files, feeds, or folders..." onkeyup="filterFiles()">

        <div class="main-card">
            <?php if (empty($allFiles)): ?>
                <div class="no-files">
                    No <code>.opml</code> files found in <code>/data/opml/</code>.
                </div>
            <?php else: ?>
                <ul class="file-list" id="fileList">
                    <?php foreach ($allFiles as $filePath): ?>
                        <?php
                        if (!isValidOpmlFile($filePath, $baseDir)) continue;

                        $slug = getCleanSlug($filePath, $baseDir);
                        $subfolder = dirname($slug);
                        $filename = basename($filePath);

                        $xml = @simplexml_load_file($filePath);
                        $displayTitle = ($xml && isset($xml->head->title)) ? (string)$xml->head->title : $filename;
                        ?>
                        <li class="file-item">
                            <div class="file-info">
                                <?php if ($subfolder !== '.' && !empty($subfolder)): ?>
                                    <span class="folder-badge">📂 <?= htmlspecialchars(str_replace('\\', '/', $subfolder)) ?></span>
                                <?php endif; ?>
                                <a href="<?= $appPath ?>/view/<?= htmlspecialchars($slug) ?>/" class="file-link">
                                    <?= htmlspecialchars($displayTitle) ?>
                                </a>
                            </div>
                            <a href="<?= $appPath ?>/download/<?= htmlspecialchars($slug) ?>/" class="download-btn">Download</a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <script>
            function filterFiles() {
                const query = document.getElementById('searchInput').value.toLowerCase();
                const items = document.querySelectorAll('#fileList .file-item');

                items.forEach(item => {
                    const text = item.innerText.toLowerCase();
                    item.style.display = text.includes(query) ? 'flex' : 'none';
                });
            }
        </script>
    <?php endif; ?>

</div>

</body>
</html>