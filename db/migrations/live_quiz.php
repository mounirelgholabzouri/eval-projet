<?php
/**
 * Migration : quiz en direct (code PIN) — quiz, sondages et leurs questions.
 * Les participants et leurs réponses ne sont PAS en base (voir includes/live.php).
 * Idempotente.
 */
require_once __DIR__ . '/../../config/database.php';
$pdo = getDB();

$pdo->exec("CREATE TABLE IF NOT EXISTS live_quiz (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    titre      VARCHAR(200) NOT NULL,
    created_by INT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// question_id renseigné : question de la banque, relue au lancement de la partie.
// Sinon : sondage saisi à la main (texte + choix_json).
$pdo->exec("CREATE TABLE IF NOT EXISTS live_questions (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    quiz_id     INT NOT NULL,
    question_id INT NULL,
    type        ENUM('quiz','sondage') NOT NULL DEFAULT 'quiz',
    texte       TEXT NULL,
    duree       SMALLINT NOT NULL DEFAULT 20,
    multiple    TINYINT(1) NOT NULL DEFAULT 0,
    choix_json  TEXT NULL,
    ordre       INT NOT NULL DEFAULT 0,
    KEY idx_lq_quiz (quiz_id),
    CONSTRAINT fk_lq_quiz FOREIGN KEY (quiz_id) REFERENCES live_quiz (id) ON DELETE CASCADE,
    CONSTRAINT fk_lq_question FOREIGN KEY (question_id) REFERENCES questions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

echo "Tables live_quiz / live_questions : OK.\n";
