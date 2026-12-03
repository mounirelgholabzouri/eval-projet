<?php
/**
 * Migration : liaison avec le simulateur externe (projet séparé).
 * - table simulateur_resultats (scores renvoyés par le simulateur)
 * - config simulateur_secret (clé HMAC des jetons) et simulateur_url
 * Idempotente.
 */
require_once __DIR__ . '/../../config/database.php';
$pdo = getDB();

if (!$pdo->query("SHOW TABLES LIKE 'simulateur_resultats'")->fetchColumn()) {
    $pdo->exec("CREATE TABLE simulateur_resultats (
        id            INT AUTO_INCREMENT PRIMARY KEY,
        stagiaire_id  INT NOT NULL,
        groupe_id     INT NULL,
        exercice      VARCHAR(150) NOT NULL DEFAULT '',
        score         DECIMAL(8,2) NOT NULL DEFAULT 0,
        total         DECIMAL(8,2) NOT NULL DEFAULT 0,
        duree_sec     INT NULL,
        details_json  MEDIUMTEXT NULL,
        ip            VARCHAR(45) NULL,
        created_at    TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_sr_stagiaire (stagiaire_id),
        KEY idx_sr_groupe (groupe_id),
        CONSTRAINT fk_sr_stagiaire FOREIGN KEY (stagiaire_id) REFERENCES stagiaires (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "Table simulateur_resultats créée.\n";
} else {
    echo "simulateur_resultats existe déjà.\n";
}

$ins = $pdo->prepare("INSERT IGNORE INTO config (cle, valeur) VALUES (?, ?)");
$ins->execute(['simulateur_secret', bin2hex(random_bytes(32))]);
$ins->execute(['simulateur_url', 'http://simulateur.test/']);
echo "Config simulateur_secret / simulateur_url : OK.\n";
