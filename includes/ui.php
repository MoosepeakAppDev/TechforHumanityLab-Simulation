<?php
// Small shared view helpers.

/** [page, pageCount, offset] for a list of $total items. */
function paginate(int $total, int $perPage, $requestedPage): array {
    $pageCount = max(1, (int)ceil($total / max(1, $perPage)));
    $page = max(1, min($pageCount, (int)$requestedPage));
    return [$page, $pageCount, ($page - 1) * $perPage];
}

/** Previous/next links. $url is an app path; the page number is appended as ?page= / &page=. */
function pagerHtml(string $url, int $page, int $pageCount, string $label = 'Pages', string $anchor = ''): string {
    if ($pageCount <= 1) {
        return '';
    }
    $link = static function (int $target) use ($url, $anchor): string {
        return htmlspecialchars(appUrl($url . (strpos($url, '?') === false ? '?' : '&') . 'page=' . $target) . $anchor, ENT_QUOTES, 'UTF-8');
    };
    $html = '<nav class="pager" aria-label="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '">';
    if ($page > 1) {
        $html .= '<a href="' . $link($page - 1) . '">Previous</a>';
    }
    $html .= '<span>Page ' . $page . ' of ' . $pageCount . '</span>';
    if ($page < $pageCount) {
        $html .= '<a href="' . $link($page + 1) . '">Next</a>';
    }
    return $html . '</nav>';
}
