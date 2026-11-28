<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
Web::page();

$f = [
    'tx'  => (string) ($_GET['tx'] ?? ''),
    'cat' => (string) ($_GET['cat'] ?? ''),
    'q'   => trim((string) ($_GET['q'] ?? '')),
    'all' => !empty($_GET['all']),
];
$where = [];
$params = [];
if ($f['tx'] === 'unknown') {
    $where[] = 'e.transmitter_id IS NULL';
} elseif ($f['tx'] !== '') {
    $where[] = 'e.transmitter_id = ?';
    $params[] = (int) $f['tx'];
}
if ($f['cat'] === 'noerr') {
    $where[] = "e.category != 'error'";
} elseif ($f['cat'] !== '') {
    $where[] = 'e.category = ?';
    $params[] = $f['cat'];
}
if ($f['q'] !== '') {
    $where[] = '(e.description LIKE ? OR e.code LIKE ? OR e.text LIKE ? OR e.account LIKE ? OR e.error LIKE ?)';
    array_push($params, ...array_fill(0, 5, '%' . $f['q'] . '%'));
}
// Periodic tests are hidden unless asked for; a missing test shows up as SUPV_LOST.
$hiddenTests = 0;
if (!$f['all']) {
    $hiddenTests = (int) Db::val('SELECT COUNT(*) FROM events e ' . ($where ? 'WHERE ' . implode(' AND ', $where) . ' AND ' : 'WHERE ') . 'NOT (' . Events::notKeepaliveSql() . ')', $params);
    $where[] = Events::notKeepaliveSql();
}
$sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$perPage = 100;
$page = max(1, (int) ($_GET['page'] ?? 1));
$total = (int) Db::val("SELECT COUNT(*) FROM events e $sqlWhere", $params);
$events = Db::all(
    "SELECT e.*, t.name AS transmitter_name FROM events e LEFT JOIN transmitters t ON t.id = e.transmitter_id
     $sqlWhere ORDER BY e.id DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage),
    $params
);
$transmitters = Db::all('SELECT id, name FROM transmitters ORDER BY name');
$txNames = array_column($transmitters, 'name', 'id');
$qs = static fn(array $o) => '?' . http_build_query(array_filter(array_merge($_GET, $o), static fn($v) => $v !== '' && $v !== null));

Web::header('Event log', 'index.php');
?>
<div class="toolbar">
    <h1>Event log</h1>
    <label class="live"><input type="checkbox" id="live" data-last-id="<?= (int) Db::val('SELECT MAX(id) FROM events e' . ($f['all'] ? '' : ' WHERE ' . Events::notKeepaliveSql())) ?>" data-all="<?= $f['all'] ? '1' : '' ?>"> Live update</label>
</div>
<?php
// Active filters as removable chips: [label, query override that removes it].
$chips = [];
if ($f['tx'] !== '') {
    $txLabel = $f['tx'] === 'unknown' ? 'Unknown accounts' : ($txNames[(int) $f['tx']] ?? 'Transmitter #' . (int) $f['tx']);
    $chips[] = ['Transmitter', $txLabel, ['tx' => null]];
}
if ($f['cat'] !== '') {
    $chips[] = ['Category', $f['cat'] === 'noerr' ? 'All except protocol errors' : (Codes::CATEGORIES[$f['cat']] ?? $f['cat']), ['cat' => null]];
}
if ($f['q'] !== '') {
    $chips[] = ['Search', '“' . $f['q'] . '”', ['q' => null]];
}
if ($f['all']) {
    $chips[] = ['Periodic tests', 'Shown', ['all' => null]];
}
$totalAll = (int) Db::val('SELECT COUNT(*) FROM events');
?>
<form class="filters card" method="get" id="filters">
    <div class="filter-fields">
        <label class="field<?= $f['tx'] !== '' ? ' is-active' : '' ?>"><span>Transmitter</span>
            <select name="tx"><option value="">All transmitters</option>
                <?php foreach ($transmitters as $t): ?><option value="<?= $t['id'] ?>"<?= $f['tx'] === (string) $t['id'] ? ' selected' : '' ?>><?= Web::h($t['name']) ?></option><?php endforeach; ?>
                <option value="unknown"<?= $f['tx'] === 'unknown' ? ' selected' : '' ?>>Unknown accounts</option>
            </select></label>
        <label class="field<?= $f['cat'] !== '' ? ' is-active' : '' ?>"><span>Category</span>
            <select name="cat"><option value="">All categories</option><option value="noerr"<?= $f['cat'] === 'noerr' ? ' selected' : '' ?>>All except protocol errors</option>
                <?php foreach (Codes::CATEGORIES as $k => $v): ?><option value="<?= $k ?>"<?= $f['cat'] === $k ? ' selected' : '' ?>><?= Web::h($v) ?></option><?php endforeach; ?>
            </select></label>
        <label class="field grow<?= $f['q'] !== '' ? ' is-active' : '' ?>"><span>Search</span>
            <input type="search" name="q" placeholder="Code, text, account, error…" value="<?= Web::h($f['q']) ?>"></label>
    </div>
    <div class="filter-toggles">
        <label class="toggle<?= $f['all'] ? ' is-active' : '' ?>" title="Periodic tests (RP) and link tests are hidden by default. A missing test is shown as a supervision event."><input type="checkbox" name="all" value="1"<?= $f['all'] ? ' checked' : '' ?>> Show periodic tests</label>
        <button class="primary small apply">Apply</button>
    </div>
</form>

<div class="filter-summary">
    <span class="count"><?php if ($chips === []): ?><?= number_format($total, 0, '.', ' ') ?> event<?= $total === 1 ? '' : 's' ?><?php else: ?><strong><?= number_format($total, 0, '.', ' ') ?></strong> of <?= number_format($totalAll, 0, '.', ' ') ?> events match<?php endif; ?></span>
    <?php foreach ($chips as [$name, $value, $remove]): ?>
        <a class="chip-filter" href="<?= Web::h($qs($remove + ['page' => null])) ?>" title="Remove this filter"><span class="chip-name"><?= Web::h($name) ?>:</span> <?= Web::h($value) ?> <span class="chip-x" aria-hidden="true">✕</span></a>
    <?php endforeach; ?>
    <?php if ($chips !== []): ?><a class="clear-filters" href="index.php">Clear all filters</a><?php endif; ?>
    <?php if ($hiddenTests > 0): ?><span class="muted small hidden-tests"><?= $hiddenTests ?> periodic test<?= $hiddenTests === 1 ? '' : 's' ?> hidden · <a href="<?= Web::h($qs(['all' => 1, 'page' => null])) ?>">show</a></span><?php endif; ?>
</div>
<div class="table-wrap"><table class="log">
<thead><tr><th>Time</th><th>Transmitter</th><th>Event</th><th>Location</th><th>Details</th><th>Reply</th></tr></thead>
<tbody>
<?php if ($events === []): ?><tr><td colspan="6" class="empty">No events.</td></tr><?php endif; ?>
<?php foreach ($events as $e):
    $loc = Events::location($e);
    $code = Rules::eventKeys($e)[0] ?? '';
    $ext = json_decode($e['extended'], true) ?: [];
    $pos = Events::position($e);
?>
<tr class="row-<?= Web::h($e['category']) ?>">
    <td class="nowrap"><a href="event.php?id=<?= $e['id'] ?>"><?= Web::time((int) $e['received_at']) ?></a></td>
    <td><?= $e['transmitter_name'] !== null ? Web::h($e['transmitter_name']) : '<span class="muted">#' . Web::h($e['account'] ?: '?') . '</span>' ?></td>
    <td><?= Web::categoryBadge($e['category']) ?> <?php if ($code !== ''): ?><code><?= Web::h($code) ?></code><?php endif; ?> <?= Web::h($e['description']) ?></td>
    <td><?= Web::h($loc['location']) ?></td>
    <td class="small"><?php
        $bits = [];
        if ($e['text'] !== '') { $bits[] = Web::h($e['text']); }
        if ($e['error'] !== '') { $bits[] = '<span class="err">' . Web::h($e['error']) . '</span>'; }
        if ($pos !== null) { $bits[] = '<a class="map-link" href="' . Web::h($pos['url']) . '" target="_blank" rel="noopener noreferrer">📍 Show on map</a>'; }
        foreach ($ext as $x) {
            if ($pos !== null && in_array($x['id'], ['X', 'Y'], true)) { continue; }
            $bits[] = Web::h((Sia::EXT_LABELS[$x['id']] ?? $x['id']) . ': ' . $x['value']);
        }
        echo implode('<br>', $bits);
    ?></td>
    <td class="nowrap"><?php if ($e['response'] !== ''): ?><span class="resp resp-<?= Web::h($e['response']) ?>"><?= Web::h($e['response']) ?></span><?php endif; ?>
        <?= $e['encrypted'] ? '<span title="Encrypted">🔒</span>' : '' ?> <span class="muted small"><?= Web::h(strtoupper($e['transport'])) ?></span></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php if ($total > $perPage): ?>
<nav class="pager">
    <?php if ($page > 1): ?><a href="<?= Web::h($qs(['page' => $page - 1])) ?>">← Newer</a><?php endif; ?>
    <span>Page <?= $page ?> of <?= (int) ceil($total / $perPage) ?> (<?= $total ?> events)</span>
    <?php if ($page * $perPage < $total): ?><a href="<?= Web::h($qs(['page' => $page + 1])) ?>">Older →</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php Web::footer();
