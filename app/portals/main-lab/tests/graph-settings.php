<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../includes/bootstrap.php';
require_once __DIR__ . '/../../../includes/layout.php';
require_once __DIR__ . '/../../../includes/components.php';

$orgId = current_user()['organization_id'] ?? 'ORG-001';
$message = '';

ensure_graph_catalog_ready();

$fonts = supported_document_fonts();
$fontSizes = supported_document_font_sizes();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $bulk = (string)($_POST['bulk_action'] ?? '');
    if ($bulk === 'save_graph_font') {
        $fontKey = (string)($_POST['graph_font'] ?? 'arial');
        $sizeKey = (string)($_POST['graph_font_size'] ?? 'normal');
        if (!isset($fonts[$fontKey])) {
            $fontKey = 'arial';
        }
        if (!isset($fontSizes[$sizeKey])) {
            $sizeKey = 'normal';
        }
        setting_repo()->getSettings($orgId);
        $saved = db()->execute(
            'UPDATE lab_settings SET graph_font = :graph_font, graph_font_size = :graph_font_size WHERE organization_id = :org',
            [
                'graph_font' => $fontKey,
                'graph_font_size' => $sizeKey,
                'org' => $orgId,
            ]
        );
        $message = $saved
            ? flash_success('Graph font saved.')
            : flash_error('Could not save graph font.');
    } elseif ($bulk === 'enable_all') {
        db()->execute('UPDATE tests SET show_graph = 1');
        $message = flash_success('Enabled graphs for all tests.');
    } elseif ($bulk === 'disable_all') {
        db()->execute('UPDATE tests SET show_graph = 0');
        $message = flash_success('Disabled graphs for all tests.');
    } else {
        $enabledIds = array_flip(array_map('strval', $_POST['graph_enabled'] ?? []));
        $scopeIds = array_values(array_unique(array_filter(array_map('strval', $_POST['graph_scope'] ?? []))));
        foreach ($scopeIds as $tid) {
            $sg = isset($enabledIds[$tid]) ? 1 : 0;
            db()->execute('UPDATE tests SET show_graph = :sg WHERE id = :id', [
                'sg' => $sg,
                'id' => $tid,
            ]);
        }
        $message = flash_success('Graph settings saved.');
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$tests = test_repo()->getTests($orgId);
$settings = setting_repo()->getSettings($orgId);
$currentGraphFont = (string)($settings['graph_font'] ?? 'arial');
$currentGraphFontSize = (string)($settings['graph_font_size'] ?? 'normal');
if (!isset($fonts[$currentGraphFont])) {
    $currentGraphFont = 'arial';
}
if (!isset($fontSizes[$currentGraphFontSize])) {
    $currentGraphFontSize = 'normal';
}

$qNorm = trim((string)preg_replace('/[^a-z0-9]+/i', ' ', strtolower($q)));
$qTokens = $qNorm === '' ? [] : array_values(array_filter(explode(' ', $qNorm)));

$renderTestCard = static function (array $t, bool $checked): string {
    $name = (string)($t['name'] ?? '');
    $code = (string)($t['code'] ?? '');
    $cat = (string)($t['category'] ?? 'General');
    $tid = e((string)$t['id']);
    $checkedAttr = $checked ? ' checked' : '';
    return '<label class="flex items-center justify-between gap-3 p-3 rounded-xl border border-slate-200 hover:bg-slate-50 cursor-pointer transition-colors">'
        . '<input type="hidden" name="graph_scope[]" value="' . $tid . '">'
        . '<div class="min-w-0">'
        . '<div class="text-xs font-bold text-slate-900 truncate">' . e($name) . '</div>'
        . '<div class="text-[11px] text-slate-500 font-mono">' . e($code) . ' &middot; ' . e($cat) . '</div>'
        . '</div>'
        . '<input type="checkbox" name="graph_enabled[]" value="' . $tid . '" class="h-4 w-4 accent-teal-600 rounded shrink-0"' . $checkedAttr . '>'
        . '</label>';
};

$checkedHtml = '';
$uncheckedHtml = '';
$checkedCount = 0;
$uncheckedCount = 0;

foreach ($tests as $t) {
    $name = (string)($t['name'] ?? '');
    $code = (string)($t['code'] ?? '');
    $cat = (string)($t['category'] ?? 'General');
    if ($qTokens !== []) {
        $hayNorm = trim((string)preg_replace('/[^a-z0-9]+/i', ' ', strtolower($name . ' ' . $code . ' ' . $cat)));
        foreach ($qTokens as $tok) {
            if (!str_contains($hayNorm, $tok)) {
                continue 2;
            }
        }
    }
    $isOn = isset($t['show_graph']) && (int)$t['show_graph'] === 1;
    if ($isOn) {
        $checkedHtml .= $renderTestCard($t, true);
        $checkedCount++;
    } else {
        $uncheckedHtml .= $renderTestCard($t, false);
        $uncheckedCount++;
    }
}

if ($checkedHtml === '') {
    $checkedHtml = '<p class="text-xs text-slate-500 p-4 col-span-full text-center">No checked tests' . ($q !== '' ? ' matched your search' : '') . '.</p>';
}
if ($uncheckedHtml === '') {
    $uncheckedHtml = '<p class="text-xs text-slate-500 p-4 col-span-full text-center">No unchecked tests' . ($q !== '' ? ' matched your search' : '') . '.</p>';
}

$graphFontOpts = '';
foreach ($fonts as $key => $f) {
    $sel = $key === $currentGraphFont ? ' selected' : '';
    $style = 'font-family: ' . e($f['family']) . '; font-weight: ' . e($f['weight']) . '; font-style: ' . e($f['style']) . ';';
    $graphFontOpts .= '<option value="' . e($key) . '" style="' . $style . '"' . $sel . '>' . e($f['name']) . '</option>';
}
$graphFontSizeOpts = '';
foreach ($fontSizes as $key => $sz) {
    $sel = $key === $currentGraphFontSize ? ' selected' : '';
    $graphFontSizeOpts .= '<option value="' . e($key) . '"' . $sel . '>' . e($sz['name']) . '</option>';
}

$previewFont = $fonts[$currentGraphFont];
$previewStyle = 'font-family: ' . e($previewFont['family']) . '; font-weight: ' . e($previewFont['weight']) . '; font-style: ' . e($previewFont['style']) . ';';

$qSafe = e($q);
$totalShown = $checkedCount + $uncheckedCount;
$content = page_header('Report Graph Settings', 'Search any test, check it to show its graph on the report, and set the graph font.');
$content .= $message;
$content .= <<<HTML
<div class="mb-5 p-4 bg-white rounded-2xl border border-slate-200/90 shadow-xs">
    <form method="post" class="flex flex-col lg:flex-row lg:items-end gap-3">
        <input type="hidden" name="bulk_action" value="save_graph_font">
        <div class="flex-1">
            <label class="block text-[11px] font-bold uppercase tracking-wide text-slate-500 mb-1">Graph Font</label>
            <select name="graph_font" class="field text-xs font-semibold">{$graphFontOpts}</select>
        </div>
        <div class="flex-1">
            <label class="block text-[11px] font-bold uppercase tracking-wide text-slate-500 mb-1">Graph Font Size</label>
            <select name="graph_font_size" class="field text-xs font-semibold">{$graphFontSizeOpts}</select>
        </div>
        <div class="flex-1 min-w-0">
            <div class="text-[11px] font-bold uppercase tracking-wide text-slate-500 mb-1">Preview</div>
            <div class="field text-sm text-slate-900" style="{$previewStyle}">HCV ELISA &nbsp; 0.45 &nbsp; Non-Reactive</div>
        </div>
        <button type="submit" class="btn btn-primary text-xs font-bold px-4 py-2 shrink-0">Save Graph Font</button>
    </form>
</div>

<div class="mb-5 p-4 bg-white rounded-2xl border border-slate-200/90 shadow-xs flex flex-col sm:flex-row items-center justify-between gap-3">
    <form method="get" class="flex-1 w-full flex items-center gap-2">
        <input type="text" name="q" value="{$qSafe}" placeholder="Search any test by name, code, or department..." class="field text-xs font-semibold flex-1">
        <button type="submit" class="btn btn-primary text-xs font-bold px-4 py-2">Search</button>
        <a href="/portals/tests/graph-settings.php" class="btn btn-secondary text-xs font-semibold px-3 py-2">Reset</a>
    </form>
    <div class="flex items-center gap-2 shrink-0">
        <form method="post">
            <input type="hidden" name="bulk_action" value="enable_all">
            <button type="submit" class="btn btn-secondary text-xs font-bold text-teal-700">Enable All</button>
        </form>
        <form method="post">
            <input type="hidden" name="bulk_action" value="disable_all">
            <button type="submit" class="btn btn-secondary text-xs font-bold text-rose-700">Disable All</button>
        </form>
    </div>
</div>

<form method="post" class="bg-white rounded-3xl border border-slate-200/90 shadow-card p-5 space-y-5">
    <div class="flex items-center justify-between border-b border-slate-100 pb-3">
        <span class="text-xs font-extrabold uppercase tracking-wider text-slate-500">All Tests ({$totalShown}) — Checked = Show Graph</span>
        <button type="submit" class="btn btn-primary text-xs font-bold px-5 py-2">Save Graph Settings</button>
    </div>

    <section class="space-y-2">
        <div class="flex items-center justify-between">
            <h2 class="text-xs font-extrabold uppercase tracking-wider text-teal-700">Checked — Show Graph ({$checkedCount})</h2>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5 max-h-[42vh] overflow-y-auto pr-1">
            {$checkedHtml}
        </div>
    </section>

    <section class="space-y-2 pt-2 border-t border-slate-100">
        <div class="flex items-center justify-between">
            <h2 class="text-xs font-extrabold uppercase tracking-wider text-slate-500">Unchecked — No Graph ({$uncheckedCount})</h2>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5 max-h-[42vh] overflow-y-auto pr-1">
            {$uncheckedHtml}
        </div>
    </section>

    <div class="flex justify-end pt-3 border-t border-slate-100">
        <button type="submit" class="btn btn-primary text-xs font-bold px-5 py-2">Save Graph Settings</button>
    </div>
</form>
HTML;

render_page('Graph Settings', 'main-lab', 'graph-settings', $content);
