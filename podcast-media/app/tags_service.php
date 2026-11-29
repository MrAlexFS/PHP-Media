<?php
declare(strict_types=1);

/**
 * Синхронизация тегов трека.
 * Принимает строку «рок, подкаст, новости» и сохраняет
 * связь многие-ко-многим в track_tags.
 */
function syncTrackTags(PDO $pdo, int $trackId, string $rawTags): array
{
    $parts = preg_split('/[,;]+/u', $rawTags) ?: [];
    $names = [];

    foreach ($parts as $part) {
        $name = mb_strtolower(trim($part), 'UTF-8');

        if ($name === '') {
            continue;
        }

        $name = clip($name, 80);

        if (!in_array($name, $names, true)) {
            $names[] = $name;
        }

        if (count($names) >= 12) {
            break;
        }
    }

    $pdo->beginTransaction();

    try {
        $delete = $pdo->prepare(
            'DELETE FROM track_tags WHERE track_id = :track_id'
        );

        $delete->execute(['track_id' => $trackId]);

        $insertTag = $pdo->prepare(
            'INSERT INTO tags (tag_name) VALUES (:name)
             ON DUPLICATE KEY UPDATE tag_name = VALUES(tag_name)'
        );

        $selectTag = $pdo->prepare(
            'SELECT id FROM tags WHERE tag_name = :name LIMIT 1'
        );

        $link = $pdo->prepare(
            'INSERT IGNORE INTO track_tags (track_id, tag_id)
             VALUES (:track_id, :tag_id)'
        );

        foreach ($names as $name) {
            $insertTag->execute(['name' => $name]);

            $selectTag->execute(['name' => $name]);
            $tagId = $selectTag->fetchColumn();

            if ($tagId === false) {
                continue;
            }

            $link->execute([
                'track_id' => $trackId,
                'tag_id' => (int) $tagId,
            ]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Ошибка синхронизации тегов: ' . $e->getMessage());

        throw $e;
    }

    return $names;
}

/**
 * Теги трека в виде строки «a, b, c».
 */
function trackTagsString(PDO $pdo, int $trackId): string
{
    $stmt = $pdo->prepare(
        'SELECT tg.tag_name
         FROM track_tags tt
         JOIN tags tg ON tg.id = tt.tag_id
         WHERE tt.track_id = :track_id
         ORDER BY tg.tag_name ASC'
    );

    $stmt->execute(['track_id' => $trackId]);

    return implode(', ', array_map(
        static fn (array $row): string => (string) $row['tag_name'],
        $stmt->fetchAll()
    ));
}

/**
 * Список тегов для подсказок в форме.
 */
function allTagNames(PDO $pdo, int $limit = 40): array
{
    $stmt = $pdo->prepare(
        'SELECT tag_name FROM tags ORDER BY tag_name ASC LIMIT :limit'
    );

    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return array_map(
        static fn (array $row): string => (string) $row['tag_name'],
        $stmt->fetchAll()
    );
}
