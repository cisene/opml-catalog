<?php
// ==========================================
// 1. CONFIGURATION & ROUTING
// ==========================================
$siteUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://$_SERVER[HTTP_HOST]";
$appPath = '/opml-catalog'; // Adjust to your catalog application web path
$opmlDirectory = $_SERVER['DOCUMENT_ROOT'] . '/data/opml/'; // Points directly to /data/opml/ at root

$activeSlug = $_GET['file'] ?? ''; 
$currentView = !empty($activeSlug) ? 'detail' : 'index';

// Initialize variables
$opmlTitle = '';
$subfolder = '';
$xmlData = null;
$jsonLdScript = '';
$catalogFiles = [];

// Helper to recursively discover all .opml files
function getOpmlFiles(string $dir, string $baseDir = ''): array {
    $files = [];
    if (empty($baseDir)) {
        $baseDir = $dir;
    }

    if (!is_dir($dir)) {
        return [];
    }

    $items = scandir($dir);
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $fullPath = $dir . '/' . $item;
        if (is_dir($fullPath)) {
            $files = array_merge($files, getOpmlFiles($fullPath, $baseDir));
        } elseif (pathinfo($item, PATHINFO_EXTENSION) === 'opml') {
            $relativePath = ltrim(str_replace($baseDir, '', $fullPath), '/\\');
            $slug = substr($relativePath, 0, -5); // strip .opml

            // Safely grab head title or fallback to filename
            $xml = @simplexml_load_file($fullPath);
            $rawTitle = (string)($xml->head->title ?? basename($item, '.opml'));
            $title = html_entity_decode($rawTitle, ENT_QUOTES | ENT_XML1, 'UTF-8');

            $files[] = [
                'slug' => str_replace('\\', '/', $slug),
                'title' => $title,
                'folder' => dirname($slug) === '.' ? '' : dirname($slug),
                'path' => $fullPath,
                'mtime' => filemtime($fullPath)
            ];
        }
    }
    return $files;
}

if ($currentView === 'detail') {
    $activeFileAbsPath = $opmlDirectory . $activeSlug . '.opml';
    
    if (file_exists($activeFileAbsPath)) {
        $xmlData = @simplexml_load_file($activeFileAbsPath);
        if ($xmlData !== false) {
            $rawTitle = (string)($xmlData->head->title ?? basename($activeFileAbsPath, '.opml'));
            $opmlTitle = html_entity_decode($rawTitle, ENT_QUOTES | ENT_XML1, 'UTF-8');
            $subfolder = dirname($activeSlug);
            $pageUrl = $siteUrl . $_SERVER['REQUEST_URI'];
            $jsonLdScript = generateOpmlJsonLd($xmlData, $opmlTitle, $pageUrl);
        } else {
            $currentView = 'error';
        }
    } else {
        $currentView = 'error';
    }
} else {
    // Collect all catalog files for the main view and generate Index DataCatalog JSON-LD
    $catalogFiles = getOpmlFiles($opmlDirectory);
    $catalogUrl = $siteUrl . $appPath;
    $jsonLdScript = generateCatalogJsonLd($catalogFiles, $catalogUrl, $siteUrl, $appPath);
}

// ==========================================
// 2. HELPER FUNCTIONS
// ==========================================

/**
 * Generates JSON-LD DataCatalog for the index page.
 */
function generateCatalogJsonLd(array $files, string $catalogUrl, string $siteUrl, string $appPath): string {
    $datasets = [];

    foreach ($files as $file) {
        $detailUrl = $siteUrl . $appPath . '?file=' . urlencode($file['slug']);
        $rawFileUrl = $siteUrl . '/data/opml/' . $file['slug'] . '.opml';
        
        $dataset = [
            "@type" => "Dataset",
            "name" => $file['title'],
            "url" => $detailUrl,
            "dateModified" => date('c', $file['mtime']),
            "distribution" => [
                [
                    "@type" => "DataDownload",
                    "encodingFormat" => "text/x-opml",
                    "contentUrl" => $rawFileUrl
                ]
            ]
        ];

        if (!empty($file['folder'])) {
            $dataset["keywords"] = str_replace('\\', '/', $file['folder']);
        }

        $datasets[] = $dataset;
    }

    $schema = [
        "@context" => "https://schema.org",
        "@type" => "DataCatalog",
        "name" => "OPML Directory Catalog",
        "description" => "A public catalog of OPML feeds and outline collections.",
        "url" => $catalogUrl,
        "dataset" => $datasets
    ];

    return '<script type="application/ld+json">' . "\n" . 
           json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . 
           "\n" . '</script>';
}

/**
 * Recursively renders OPML nodes into nested collapsible structures.
 */
function renderOpmlOutline(SimpleXMLElement $element): string {
    $html = '<ul class="opml-tree">';
    
    foreach ($element->outline as $outline) {
        $attrs = [];
        foreach ($outline->attributes() as $k => $v) {
            $attrs[strtolower($k)] = (string)$v;
        }

        $rawText = $attrs['title'] ?? $attrs['text'] ?? 'Untitled Feed';
        $cleanText = html_entity_decode($rawText, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $text = htmlspecialchars($cleanText, ENT_QUOTES, 'UTF-8');

        $rawDesc = $attrs['description'] ?? $attrs['abstract'] ?? '';
        $cleanDesc = html_entity_decode($rawDesc, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $description = htmlspecialchars($cleanDesc, ENT_QUOTES, 'UTF-8');

        $xmlUrl = $attrs['xmlurl'] ?? $attrs['rssurl'] ?? $attrs['feedurl'] ?? '';
        $htmlUrl = $attrs['htmlurl'] ?? $attrs['link'] ?? '';

        if (empty($xmlUrl) && !empty($attrs['url'])) {
            $type = strtolower($attrs['type'] ?? '');
            if (in_array($type, ['rss', 'atom']) || !empty($htmlUrl) || strpos($attrs['url'], 'xml') !== false || strpos($attrs['url'], 'rss') !== false || strpos($attrs['url'], 'feed') !== false) {
                $xmlUrl = $attrs['url'];
            } else if (empty($htmlUrl)) {
                $xmlUrl = $attrs['url'];
            }
        }

        $hasChildren = isset($outline->outline) && count($outline->outline) > 0;

        $html .= '<li class="outline-node' . ($hasChildren ? ' is-folder' : ' is-leaf') . '">';

        if ($hasChildren) {
            $html .= '<details open>';
            $html .= '<summary class="folder-title">📁 ' . $text . '</summary>';
            
            if (!empty($htmlUrl)) {
                $html .= ' <a href="' . htmlspecialchars($htmlUrl, ENT_QUOTES, 'UTF-8') . '" class="site-link" target="_blank" rel="noopener">Website</a>';
            }

            $html .= renderOpmlOutline($outline);
            $html .= '</details>';
        } else {
            $html .= '<span class="node-title">' . $text . '</span>';

            if (!empty($xmlUrl)) {
                $html .= ' <a href="' . htmlspecialchars($xmlUrl, ENT_QUOTES, 'UTF-8') . '" class="rss-link" target="_blank" rel="noopener">RSS Feed</a>';
            }

            if (!empty($htmlUrl) && $htmlUrl !== $xmlUrl) {
                $html .= ' <a href="' . htmlspecialchars($htmlUrl, ENT_QUOTES, 'UTF-8') . '" class="site-link" target="_blank" rel="noopener">Website</a>';
            }

            if (!empty($description)) {
                $html .= '<div class="node-desc">' . $description . '</div>';
            }
        }

        $html .= '</li>';
    }

    $html .= '</ul>';
    return $html;
}

/**
 * Collects leaf node feed items for Schema.org DataFeed.
 */
function extractDataFeedItems(SimpleXMLElement $element): array {
    $items = [];

    foreach ($element->outline as $outline) {
        $attrs = [];
        foreach ($outline->attributes() as $k => $v) {
            $attrs[strtolower($k)] = (string)$v;
        }

        $title = html_entity_decode($attrs['title'] ?? $attrs['text'] ?? 'Untitled Feed', ENT_QUOTES | ENT_XML1, 'UTF-8');
        $desc  = html_entity_decode($attrs['description'] ?? $attrs['abstract'] ?? '', ENT_QUOTES | ENT_XML1, 'UTF-8');
        
        $xmlUrl  = $attrs['xmlurl'] ?? $attrs['rssurl'] ?? $attrs['feedurl'] ?? '';
        $htmlUrl = $attrs['htmlurl'] ?? $attrs['link'] ?? '';

        if (empty($xmlUrl) && !empty($attrs['url'])) {
            $type = strtolower($attrs['type'] ?? '');
            if (in_array($type, ['rss', 'atom']) || !empty($htmlUrl) || strpos($attrs['url'], 'xml') !== false || strpos($attrs['url'], 'rss') !== false) {
                $xmlUrl = $attrs['url'];
            } else if (empty($htmlUrl)) {
                $xmlUrl = $attrs['url'];
            }
        }

        $hasChildren = isset($outline->outline) && count($outline->outline) > 0;

        if ($hasChildren) {
            $items = array_merge($items, extractDataFeedItems($outline));
        } else if (!empty($xmlUrl)) {
            $feedItem = [
                "@type" => "DataFeedItem",
                "item" => [
                    "@type" => "DataFeed",
                    "name" => $title,
                    "encodingFormat" => "application/rss+xml",
                    "url" => $xmlUrl
                ]
            ];
            if (!empty($desc)) {
                $feedItem["item"]["description"] = $desc;
            }
            if (!empty($htmlUrl) && $htmlUrl !== $xmlUrl) {
                $feedItem["item"]["sameAs"] = $htmlUrl;
            }
            $items[] = $feedItem;
        }
    }
    return $items;
}

/**
 * Generates the complete JSON-LD script tag for detail views.
 */
function generateOpmlJsonLd(SimpleXMLElement $xml, string $pageTitle, string $pageUrl): string {
    $feedItems = extractDataFeedItems($xml->body);

    $schema = [
        "@context" => "https://schema.org",
        "@type" => "DataFeed",
        "name" => $pageTitle,
        "url" => $pageUrl,
        "dataFeedElement" => $feedItems
    ];

    return '<script type="application/ld+json">' . "\n" . 
           json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . 
           "\n" . '</script>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $currentView === 'detail' ? htmlspecialchars($opmlTitle) . ' - OPML Catalog' : 'OPML Catalog' ?></title>
    
    <?php if ($currentView === 'detail'): ?>
        <link rel="alternate" type="text/x-opml" title="<?= htmlspecialchars($opmlTitle) ?>" href="<?= $siteUrl ?>/data/opml/<?= htmlspecialchars($activeSlug) ?>.opml">
    <?php endif; ?>

    <!-- Renders DataCatalog JSON-LD on Index View & DataFeed JSON-LD on Detail View -->
    <?= $jsonLdScript ?>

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
        .main-card { background: var(--card-bg); border-radius: 8px; border: 1px solid var(--border-color); box-shadow: 0 4px 6px rgba(0,0,0,0.03); padding: 1.5rem; }
        .folder-badge { font-size: 0.75rem; color: var(--muted-color); text-transform: uppercase; font-weight: bold; margin-bottom: 2px; }

        /* Index Directory List */
        .file-list { list-style: none; padding: 0; margin: 0; }
        .file-item { display: flex; justify-content: space-between; align-items: center; padding: 0.85rem 0; border-bottom: 1px solid var(--border-color); }
        .file-item:last-child { border-bottom: none; }
        .file-info { display: flex; flex-direction: column; }
        .file-link { text-decoration: none; color: var(--primary-color); font-size: 1.1rem; font-weight: 600; }
        .file-link:hover { text-decoration: underline; }
        .download-btn { background-color: var(--primary-color); color: #fff; text-decoration: none; padding: 0.4rem 0.86rem; border-radius: 4px; font-size: 0.85rem; font-weight: 600; }
        .download-btn:hover { opacity: 0.85; }

        /* OPML Recursive Tree Hierarchy */
        .opml-content ul.opml-tree { list-style-type: none; padding-left: 1rem; margin: 0.25rem 0; border-left: 2px solid var(--border-color); }
        .opml-content > ul.opml-tree { padding-left: 0; border-left: none; }
        li.outline-node { margin: 0.35rem 0; padding-left: 0.5rem; }
        li.is-leaf { padding-left: 1.2rem; margin-bottom: 0.75rem; }

        /* Interactive Collapsible Folder Nodes */
        details { margin: 0.2rem 0; }
        summary.folder-title { font-weight: 700; color: #111; cursor: pointer; user-select: none; padding: 2px 6px; border-radius: 4px; display: inline-block; }
        summary.folder-title:hover { background-color: rgba(0, 0, 0, 0.04); }

        /* Feed Node Titles & Action Buttons */
        .node-title { font-weight: 600; margin-right: 4px; }
        .node-desc { font-size: 0.85rem; color: var(--muted-color); margin: 2px 0 6px 0; line-height: 1.4; }
        .rss-link, .site-link { text-decoration: none; font-size: 0.72rem; font-weight: bold; padding: 2px 6px; border-radius: 3px; margin-left: 4px; text-transform: uppercase; display: inline-block; vertical-align: middle; line-height: 1; }
        .rss-link { color: var(--rss-color); border: 1px solid var(--rss-color); }
        .rss-link:hover { background-color: var(--rss-color); color: #fff; }
        .site-link { color: var(--primary-color); border: 1px solid var(--primary-color); }
        .site-link:hover { background-color: var(--primary-color); color: #fff; }
    </style>
</head>
<body>

<div class="container">
    <?php if ($currentView === 'detail'): ?>
        
        <div class="nav-bar">
            <a href="<?= $appPath ?>" class="back-link">← Back to Catalog</a>
        </div>

        <div class="main-card">
            <?php if ($subfolder !== '.' && !empty($subfolder)): ?>
                <div class="folder-badge">📂 <?= htmlspecialchars(str_replace('\\', '/', $subfolder)) ?></div>
            <?php endif; ?>

            <h1><?= htmlspecialchars($opmlTitle) ?></h1>

            <div class="raw-file-meta" style="margin-bottom: 1.5rem; font-size: 0.9rem; color: var(--muted-color);">
                <strong>Raw OPML Source:</strong> 
                <a href="<?= $siteUrl ?>/data/opml/<?= htmlspecialchars($activeSlug) ?>.opml" style="color: var(--primary-color);">
                    <?= $siteUrl ?>/data/opml/<?= htmlspecialchars($activeSlug) ?>.opml
                </a>
            </div>

            <div class="opml-content">
                <?php 
                if (isset($xmlData->body)) {
                    echo renderOpmlOutline($xmlData->body); 
                }
                ?>
            </div>
        </div>

    <?php elseif ($currentView === 'error'): ?>
        
        <div class="main-card">
            <h1>File Not Found</h1>
            <p>The requested OPML file could not be located.</p>
            <a href="<?= $appPath ?>" class="back-link">← Back to Catalog</a>
        </div>

    <?php else: ?>
        
        <div class="main-card">
            <h1>OPML Directory Catalog</h1>
            
            <?php if (empty($catalogFiles)): ?>
                <p style="color: var(--muted-color);">No .opml files were found in <code><?= htmlspecialchars($opmlDirectory) ?></code>.</p>
            <?php else: ?>
                <ul class="file-list">
                    <?php foreach ($catalogFiles as $file): ?>
                        <li class="file-item">
                            <div class="file-info">
                                <?php if (!empty($file['folder'])): ?>
                                    <span class="folder-badge">📂 <?= htmlspecialchars(str_replace('\\', '/', $file['folder'])) ?></span>
                                <?php endif; ?>
                                <a href="<?= $appPath ?>?file=<?= urlencode($file['slug']) ?>" class="file-link">
                                    <?= htmlspecialchars($file['title']) ?>
                                </a>
                            </div>
                            <a href="<?= $siteUrl ?>/data/opml/<?= htmlspecialchars($file['slug']) ?>.opml" class="download-btn" download>
                                Download OPML
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

    <?php endif; ?>
</div>

</body>
</html>