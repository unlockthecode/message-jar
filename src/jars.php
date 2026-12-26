<?php
declare(strict_types=1);

/**
 * Data access for jars.
 * Returns plain arrays. No HTML. No session. Just DB + logic.
 */

/**
 * Active jars, ordered for display. Used on the user-facing dashboard.
 */
function jars_active(): array
{
    $stmt = db()->query(
        'SELECT id, name, category, description, emoji, theme_color, display_order
         FROM jars
         WHERE is_active = 1
         ORDER BY display_order ASC, id ASC'
    );
    return $stmt->fetchAll();
}

/**
 * All jars, with message counts. Used in the admin list.
 * The subquery counts ALL messages, active or not, so the admin sees reality.
 */
function jars_all_with_counts(): array
{
    $sql = "SELECT j.id, j.name, j.category, j.description, j.emoji, j.theme_color,
                   j.is_active, j.display_order, j.created_at, j.updated_at,
                   (SELECT COUNT(*) FROM messages m WHERE m.jar_id = j.id) AS message_count
            FROM jars j
            ORDER BY j.display_order ASC, j.id ASC";
    return db()->query($sql)->fetchAll();
}

/**
 * Single jar by id. Null if not found.
 */
function jar_find(int $id): ?array
{
    $stmt = db()->prepare(
        'SELECT id, name, category, description, emoji, theme_color,
                is_active, display_order, created_at, updated_at
         FROM jars WHERE id = ? LIMIT 1'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Next display_order value for a new jar (appends to the end).
 */
function jar_next_order(): int
{
    $row = db()->query('SELECT COALESCE(MAX(display_order), -1) + 1 AS n FROM jars')->fetch();
    return (int)($row['n'] ?? 0);
}

/**
 * Insert a new jar. Returns the new id.
 */
function jar_create(array $data): int
{
    $stmt = db()->prepare(
        'INSERT INTO jars (name, category, description, emoji, theme_color, is_active, display_order)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $data['name'],
        $data['category']    ?: null,
        $data['description'] ?: null,
        $data['emoji']       ?: null,
        $data['theme_color'] ?: null,
        $data['is_active'] ? 1 : 0,
        $data['display_order'],
    ]);
    return (int)db()->lastInsertId();
}

/**
 * Update an existing jar.
 */
function jar_update(int $id, array $data): void
{
    $stmt = db()->prepare(
        'UPDATE jars
         SET name = ?, category = ?, description = ?, emoji = ?, theme_color = ?,
             is_active = ?, display_order = ?
         WHERE id = ?'
    );
    $stmt->execute([
        $data['name'],
        $data['category']    ?: null,
        $data['description'] ?: null,
        $data['emoji']       ?: null,
        $data['theme_color'] ?: null,
        $data['is_active'] ? 1 : 0,
        $data['display_order'],
        $id,
    ]);
}

/**
 * Delete a jar. Messages cascade automatically.
 */
function jar_delete(int $id): void
{
    $stmt = db()->prepare('DELETE FROM jars WHERE id = ?');
    $stmt->execute([$id]);
}

/**
 * Toggle the is_active flag.
 */
function jar_toggle(int $id): void
{
    $stmt = db()->prepare('UPDATE jars SET is_active = 1 - is_active WHERE id = ?');
    $stmt->execute([$id]);
}

/**
 * Persist a full drag-and-drop ordering.
 *
 * $groups is the category layout as the admin page currently displays
 * it, top to bottom:
 *   [ ['category' => 'Feelings', 'ids' => [3, 1, 7]], ... ]
 * display_order is rewritten 1..N across all groups in that sequence,
 * so both jar order and whole-category order come from one number, and
 * each jar's category is re-applied from the block it sits in (so a jar
 * dragged into another category actually moves there).
 *
 * Runs in one transaction: the save either applies completely or not at
 * all. Unknown/duplicate ids abort the whole save (returns 0) so the
 * page reloads and shows the server's order instead of a half-applied
 * client view.
 */
function jar_reorder(array $groups): int
{
    $pdo = db();

    // Flatten + validate first: every jar must exist exactly once.
    $flat = [];
    foreach ($groups as $group) {
        if (!is_array($group) || !isset($group['ids']) || !is_array($group['ids'])) {
            return 0;
        }
        $cat = trim((string)($group['category'] ?? ''));
        if ($cat === '__uncategorized__') {
            $cat = '';
        }
        $cat = mb_substr($cat, 0, 50); // column limit
        foreach ($group['ids'] as $id) {
            $id = (int)$id;
            if ($id <= 0 || isset($flat[$id])) {
                return 0;
            }
            $flat[$id] = $cat;
        }
    }
    if (!$flat) {
        return 0;
    }

    $ids = array_keys($flat);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id FROM jars WHERE id IN ($placeholders)");
    $stmt->execute($ids);
    $found = array_map('intval', array_column($stmt->fetchAll(), 'id'));
    if (count($found) !== count($ids)) {
        return 0; // client sent ids that do not exist — reject the save
    }

    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare('UPDATE jars SET display_order = ?, category = ? WHERE id = ?');
        $position = 0;
        foreach ($flat as $id => $cat) {
            $position++;
            $upd->execute([$position, $cat === '' ? null : $cat, $id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return $position;
}

/**
 * Validate raw form input for a jar.
 * Returns [cleanData, errors].
 */
function jar_validate(array $in): array
{
    $errors = [];

    $name = trim((string)($in['name'] ?? ''));
    if ($name === '') {
        $errors[] = 'Name is required.';
    } elseif (mb_strlen($name) > 100) {
        $errors[] = 'Name must be 100 characters or fewer.';
    }

    $category = trim((string)($in['category'] ?? ''));
    if (mb_strlen($category) > 50) {
        $errors[] = 'Category must be 50 characters or fewer.';
    }

    $description = trim((string)($in['description'] ?? ''));
    if (mb_strlen($description) > 255) {
        $errors[] = 'Description must be 255 characters or fewer.';
    }

    $emoji = trim((string)($in['emoji'] ?? ''));
    if ($emoji !== '' && mb_strlen($emoji) > 8) {
        // Allow multi-codepoint emoji like 👨‍👩‍👧 (family) but not a novel
        $errors[] = 'Emoji looks too long.';
    }

    $color = trim((string)($in['theme_color'] ?? ''));
    if ($color !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
        $errors[] = 'Theme color must be a hex value like #ff8fab.';
    }

    $order = (int)($in['display_order'] ?? 0);
    if ($order < 0 || $order > 100000) {
        $errors[] = 'Display order must be a positive number.';
    }

    $active = !empty($in['is_active']);

    return [[
        'name'          => $name,
        'category'      => $category,
        'description'   => $description,
        'emoji'         => $emoji,
        'theme_color'   => $color,
        'display_order' => $order,
        'is_active'     => $active,
    ], $errors];
}
/**
 * List every distinct category currently in use, alphabetically.
 * Used to populate the datalist on the jar edit form.
 */
function jar_categories(): array
{
    $stmt = db()->query(
        "SELECT DISTINCT category FROM jars
         WHERE category IS NOT NULL AND category != ''
         ORDER BY category ASC"
    );
    return array_column($stmt->fetchAll(), 'category');
}
/**
 * Active jars grouped by category, ready for the dashboard.
 *
 * Returns an array of groups in this shape:
 *   [
 *     ['label' => 'Feelings',        'slug' => 'feelings',        'jars' => [...]],
 *     ['label' => 'Time of Day',     'slug' => 'time-of-day',     'jars' => [...]],
 *     ['label' => 'Uncategorized',   'slug' => '__uncategorized__', 'jars' => [...]],
 *   ]
 *
 * Empty categories (no active jars) are omitted entirely.
 * Uncategorized jars are always last.
 */
function jars_active_grouped(): array
{
    $jars = jars_active(); // existing function, already filters is_active = 1

    $groups = [];
    foreach ($jars as $jar) {
        $cat = trim((string)($jar['category'] ?? ''));
        $key = $cat !== '' ? $cat : '__uncategorized__';
        $groups[$key][] = $jar;
    }

    // Follow the admin drag order: jars_active() is already sorted by
    // display_order, so first appearance = category position. Only the
    // Uncategorized group is pinned last.
    $keys = array_keys($groups);
    usort($keys, function ($a, $b) {
        if ($a === '__uncategorized__') return 1;
        if ($b === '__uncategorized__') return -1;
        return 0; // stable sort preserves display_order
    });

    $result = [];
    foreach ($keys as $key) {
        $label = $key === '__uncategorized__' ? 'Uncategorized' : $key;
        $slug  = 'dash-' . substr(md5($label), 0, 12);
        $result[] = [
            'label' => $label,
            'slug'  => $slug,
            'jars'  => $groups[$key],
        ];
    }

    return $result;
}