<?php
// MULTIAIR — fonctions communes (config, base, session, utilitaires)
declare(strict_types=1);

// Version du code déployé — visible dans api.php?r=ping, dans check.php et dans la page.
const MA_VERSION = '2026-12-03a';

function ma_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = __DIR__ . '/config.php';
        if (!is_file($file)) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo "config.php manquant : copier config.example.php en config.php et le compléter.";
            exit;
        }
        $cfg = require $file;
        date_default_timezone_set($cfg['timezone'] ?? 'Europe/Paris');
    }
    return $cfg;
}

function ma_db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $cfg = ma_config();
        $path = $cfg['db_path'];
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        // Réparation en cours (ma_base_reparer) : on attend la bascule au lieu d'écrire dans l'ancien fichier.
        ma_base_attendre_maintenance();
        $fresh = !is_file($path);
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        ma_migrate($pdo, $fresh);
        try {
            ma_base_sauvegarde_quotidienne($pdo);
        } catch (Throwable $e) {
            error_log('MULTIAIR sauvegarde quotidienne : ' . $e->getMessage());
        }
    }
    return $pdo;
}

// ------------------------------------------------------------------ Maintenance de la base
// Sauvegarde quotidienne (data/sauvegardes, fermé au web), contrôle d'intégrité et réparation :
// la réparation reconstruit la base dans un fichier neuf (tables recopiées, index recréés), vérifie
// l'intégrité puis bascule ; l'ancien fichier est gardé dans data/sauvegardes.

const MA_SAUVEGARDES_GARDEES = 7;

function ma_base_dossier_sauvegardes(): string
{
    $dir = dirname(ma_config()['db_path']) . '/sauvegardes';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return $dir;
}

function ma_base_verrou(): string
{
    return dirname(ma_config()['db_path']) . '/maintenance.lock';
}

/** Attend la fin d'une réparation en cours (20 s au plus ; un verrou de plus de 5 min est ignoré). */
function ma_base_attendre_maintenance(): void
{
    $lock = ma_base_verrou();
    $fin = microtime(true) + 20;
    while (is_file($lock) && time() - (int) @filemtime($lock) < 300) {
        if (microtime(true) > $fin) {
            throw new RuntimeException('Base de données en maintenance, réessayez dans une minute.');
        }
        usleep(250000);
        clearstatcache(true, $lock);
    }
}

/** Connexion directe, sans mise à niveau ni sauvegarde (contrôle, réparation). */
function ma_base_ouvrir_brut(string $path): PDO
{
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    return $pdo;
}

/** Résultat de PRAGMA quick_check / integrity_check : ['ok'] si la base est saine. */
function ma_base_controle(PDO $pdo, bool $complet = false): array
{
    try {
        $lignes = $pdo->query($complet ? 'PRAGMA integrity_check(50)' : 'PRAGMA quick_check(50)')->fetchAll(PDO::FETCH_COLUMN);
        return $lignes ?: ['(aucun résultat)'];
    } catch (Throwable $e) {
        return ['erreur : ' . $e->getMessage()];
    }
}

function ma_base_q(string $nom): string
{
    return '"' . str_replace('"', '""', $nom) . '"';
}

/** Copie cohérente de la base (VACUUM INTO, sinon copie du fichier) et contrôle rapide. */
function ma_base_sauvegarder(PDO $pdo, string $motif): array
{
    $dir = ma_base_dossier_sauvegardes();
    $fichier = $dir . '/multiair_' . date('Y-m-d_His') . '_' . $motif . '.sqlite';
    $res = ['date' => ma_now(), 'fichier' => basename($fichier), 'methode' => 'vacuum_into', 'erreur' => null];
    try {
        $pdo->exec('VACUUM INTO ' . $pdo->quote($fichier));
    } catch (Throwable $e) {
        @unlink($fichier);
        $res['methode'] = 'copie';
        $res['erreur'] = $e->getMessage();
        if (!@copy(ma_config()['db_path'], $fichier)) {
            $res['fichier'] = null;
            $res['erreur'] .= ' ; copie du fichier impossible';
        }
    }
    $res['taille'] = $res['fichier'] ? (int) @filesize($fichier) : 0;
    $res['controle'] = ma_base_controle($pdo);
    // On ne garde que les dernières sauvegardes automatiques ; les copies de réparation restent.
    $auto = glob($dir . '/multiair_*_quotidienne.sqlite') ?: [];
    rsort($auto);
    foreach (array_slice($auto, MA_SAUVEGARDES_GARDEES) as $vieux) {
        @unlink($vieux);
    }
    return $res;
}

/** Une sauvegarde par jour, faite par la première requête de la journée. */
function ma_base_sauvegarde_quotidienne(PDO $pdo): void
{
    $dir = ma_base_dossier_sauvegardes();
    $marque = $dir . '/derniere.json';
    $jour = date('Y-m-d');
    $lire = fn() => is_file($marque) ? (json_decode((string) @file_get_contents($marque), true) ?: []) : [];
    if (($lire()['jour'] ?? '') === $jour) {
        return;
    }
    // Verrou par création de dossier (atomique, y compris sur les disques réseau des hébergements mutualisés).
    $verrou = $dir . '/.sauvegarde_en_cours';
    clearstatcache(true, $verrou);
    if (is_dir($verrou) && time() - (int) @filemtime($verrou) > 600) {
        @rmdir($verrou); // reste d'une sauvegarde interrompue
    }
    if (!@mkdir($verrou)) {
        return;
    }
    try {
        clearstatcache(true, $marque);
        if (($lire()['jour'] ?? '') === $jour) {
            return;
        }
        $res = ma_base_sauvegarder($pdo, 'quotidienne');
        @file_put_contents($marque, json_encode(['jour' => $jour] + $res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        if ($res['controle'] !== ['ok']) {
            $detail = implode("\n", array_slice($res['controle'], 0, 10));
            error_log('MULTIAIR : contrôle de la base en échec — ' . $detail);
            $alerte = (string) (ma_config()['recovery_email'] ?? '');
            if ($alerte !== '') {
                @ma_send_mail($alerte, '[MULTIAIR] Base de données à réparer',
                    "Le contrôle quotidien de la base MULTIAIR a trouvé une anomalie :\n\n" . $detail
                    . "\n\nUne sauvegarde du jour a été faite (" . ($res['fichier'] ?? 'aucune') . ").\n"
                    . "Réparation : api.php?r=base/reparer (POST, clé API ou compte administrateur).");
            }
        }
    } finally {
        @rmdir($verrou);
    }
}

/** État de la base : version SQLite, taille, contrôle, nombre de lignes par table, sauvegardes. */
function ma_base_etat(bool $complet = false): array
{
    $path = ma_config()['db_path'];
    $pdo = ma_base_ouvrir_brut($path);
    $pragma = function (string $nom) use ($pdo) {
        try {
            return $pdo->query("PRAGMA $nom")->fetchColumn();
        } catch (Throwable $e) {
            return 'erreur : ' . $e->getMessage();
        }
    };
    $tables = [];
    foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        try {
            $tables[$t] = (int) $pdo->query('SELECT count(*) FROM ' . ma_base_q($t) . ' NOT INDEXED')->fetchColumn();
        } catch (Throwable $e) {
            $tables[$t] = 'erreur : ' . $e->getMessage();
        }
    }
    $fichiers = function (string $dir) {
        $l = [];
        foreach (glob($dir . '/*') ?: [] as $f) {
            if (is_file($f)) {
                $l[] = ['nom' => basename($f), 'taille' => (int) filesize($f), 'modifie' => date('Y-m-d H:i:s', (int) filemtime($f))];
            }
        }
        return $l;
    };
    $dir = ma_base_dossier_sauvegardes();
    return [
        'sqlite' => $pdo->query('SELECT sqlite_version()')->fetchColumn(),
        'taille' => (int) @filesize($path),
        'journal_mode' => $pragma('journal_mode'),
        'page_size' => $pragma('page_size'),
        'page_count' => $pragma('page_count'),
        'freelist_count' => $pragma('freelist_count'),
        'controle' => ma_base_controle($pdo, $complet),
        'controle_type' => $complet ? 'integrity_check' : 'quick_check',
        'tables' => $tables,
        'fichiers_data' => $fichiers(dirname($path)),
        'sauvegardes' => $fichiers($dir),
        'derniere_sauvegarde' => is_file($dir . '/derniere.json') ? json_decode((string) file_get_contents($dir . '/derniere.json'), true) : null,
        'espace_libre' => @disk_free_space(dirname($path)) ?: null,
    ];
}

/**
 * Reconstruit la base : nouveau fichier avec le même schéma, toutes les lignes recopiées (lecture sans
 * index), compteurs AUTOINCREMENT repris, index recréés, integrity_check, puis bascule. Pendant ce temps
 * les autres requêtes attendent (verrou de maintenance). Sans perte de ligne, sinon on n'échange rien
 * (sauf $forcer). L'ancien fichier est gardé dans data/sauvegardes (…_corrompue.sqlite).
 */
function ma_base_reparer(bool $forcer = false): array
{
    $path = ma_config()['db_path'];
    $dir = dirname($path);
    $sauv = ma_base_dossier_sauvegardes();
    $ts = date('Y-m-d_His');
    $tmp = $dir . '/multiair_reparation.sqlite';
    $lock = ma_base_verrou();
    $rapport = ['debut' => ma_now()];
    @set_time_limit(600);
    ignore_user_abort(true);
    if (@file_put_contents($lock, ma_now()) === false) {
        throw new RuntimeException('Impossible de poser le verrou de maintenance dans ' . $dir);
    }
    $old = $new = null;
    try {
        sleep(2); // laisse finir les requêtes déjà commencées
        $old = ma_base_ouvrir_brut($path);
        $rapport['controle_avant'] = ma_base_controle($old, true);

        foreach ([$tmp, $tmp . '-journal'] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        $schema = $old->query("SELECT type, name, sql FROM sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' ORDER BY rowid")->fetchAll();
        $userVersion = (int) $old->query('PRAGMA user_version')->fetchColumn();

        // 1. Tables vides dans le fichier neuf.
        $new = ma_base_ouvrir_brut($tmp);
        foreach ($schema as $s) {
            if ($s['type'] === 'table') {
                $new->exec($s['sql']);
            }
        }
        $new = null;

        // 2. Données recopiées, sans passer par les index (ce sont souvent eux qui sont abîmés).
        $old->exec('ATTACH DATABASE ' . $old->quote($tmp) . ' AS neuve');
        $old->exec('BEGIN IMMEDIATE');
        $copie = [];
        $perte = false;
        foreach ($schema as $s) {
            if ($s['type'] !== 'table') {
                continue;
            }
            $q = ma_base_q($s['name']);
            $cols = implode(', ', array_map('ma_base_q', array_column($old->query("PRAGMA main.table_info($q)")->fetchAll(), 'name')));
            $avant = (int) $old->query("SELECT count(*) FROM main.$q NOT INDEXED")->fetchColumn();
            $erreur = null;
            try {
                $old->exec("INSERT INTO neuve.$q ($cols) SELECT $cols FROM main.$q NOT INDEXED");
            } catch (Throwable $e) {
                // Lecture en bloc impossible : ligne à ligne, dans l'ordre des rowid.
                $erreur = $e->getMessage();
                $old->exec("DELETE FROM neuve.$q");
                $ins = $old->prepare("INSERT INTO neuve.$q ($cols) SELECT $cols FROM main.$q NOT INDEXED WHERE rowid = ?");
                $dernier = 0;
                for ($essais = 0; $essais < 100000; $essais++) {
                    try {
                        $suivant = $old->query("SELECT rowid FROM main.$q NOT INDEXED WHERE rowid > $dernier ORDER BY rowid LIMIT 1")->fetchColumn();
                    } catch (Throwable $e2) {
                        break;
                    }
                    if ($suivant === false) {
                        break;
                    }
                    $dernier = (int) $suivant;
                    try {
                        $ins->execute([$dernier]);
                    } catch (Throwable $e3) {
                        // ligne illisible : perdue
                    }
                }
            }
            $apres = (int) $old->query("SELECT count(*) FROM neuve.$q")->fetchColumn();
            $copie[$s['name']] = ['avant' => $avant, 'apres' => $apres] + ($erreur ? ['erreur' => $erreur] : []);
            if ($apres < $avant) {
                $perte = true;
            }
        }
        // Compteurs AUTOINCREMENT : les identifiants déjà donnés ne sont jamais réattribués.
        $seqNeuve = (bool) $old->query("SELECT count(*) FROM neuve.sqlite_master WHERE name = 'sqlite_sequence'")->fetchColumn();
        $seqMain = (bool) $old->query("SELECT count(*) FROM main.sqlite_master WHERE name = 'sqlite_sequence'")->fetchColumn();
        if ($seqNeuve && $seqMain) {
            $old->exec('DELETE FROM neuve.sqlite_sequence');
            $old->exec('INSERT INTO neuve.sqlite_sequence (name, seq) SELECT name, seq FROM main.sqlite_sequence');
        }
        $old->exec('COMMIT');
        $old->exec('DETACH DATABASE neuve');
        $rapport['tables'] = $copie;

        // 3. Index (et déclencheurs / vues éventuels) recréés à partir des données.
        $new = ma_base_ouvrir_brut($tmp);
        foreach ($schema as $s) {
            if ($s['type'] !== 'table') {
                $new->exec($s['sql']);
            }
        }
        $new->exec('PRAGMA user_version = ' . $userVersion);
        $rapport['controle_apres'] = ma_base_controle($new, true);
        $new = null;

        if ($rapport['controle_apres'] !== ['ok']) {
            throw new RuntimeException('La base reconstruite n\'est pas saine : ' . implode(' | ', $rapport['controle_apres']));
        }
        if ($perte && !$forcer) {
            $rapport['resultat'] = 'non basculée : des lignes n\'ont pas pu être relues (voir « tables ») ; relancer avec forcer=1 pour accepter la perte';
            @unlink($tmp);
            return $rapport;
        }

        // 4. Bascule : l'ancien fichier part dans data/sauvegardes, le neuf prend sa place.
        $old = null;
        $corrompue = $sauv . '/multiair_' . $ts . '_corrompue.sqlite';
        if (!@rename($path, $corrompue)) {
            throw new RuntimeException('Impossible de mettre de côté l\'ancien fichier');
        }
        if (is_file($path . '-journal')) {
            @rename($path . '-journal', $corrompue . '-journal');
        }
        if (!@rename($tmp, $path)) {
            @rename($corrompue, $path);
            throw new RuntimeException('Impossible de mettre en place le fichier reconstruit (ancien fichier remis)');
        }
        $rapport['ancien_fichier'] = basename($corrompue);
        $rapport['resultat'] = 'base reconstruite et en service';
        return $rapport;
    } catch (Throwable $e) {
        if ($old instanceof PDO && $old->inTransaction()) {
            $old->rollBack();
        }
        $rapport['resultat'] = 'échec : ' . $e->getMessage();
        return $rapport;
    } finally {
        $old = $new = null;
        @unlink($lock);
    }
}

/**
 * Met la base à niveau. On ne se fie pas à un numéro de version (la date du fichier change
 * selon le mode de transfert FTP) : on regarde réellement ce qui manque dans la base.
 */
function ma_migrate(PDO $pdo, bool $fresh): void
{
    // Tables et colonnes attendues par le code. Toute absence déclenche la mise à niveau.
    $tables = ['parametres', 'executions_log', 'rep_fiches', 'rep_demandes', 'rep_messages', 'distributeurs',
        'rep_contacts', 'rep_regles', 'rep_evenements', 'rep_clients', 'rep_equipements',
        'chat_messages', 'chat_leads', 'routage', 'adv_demandes', 'cso_devis', 'cso_lignes',
        'cso_relances', 'cee_leads', 'cee_conversations', 'cee_actions', 'rep_pieces', 'rep_connexions'];
    $colonnes = [
        'chat_leads' => ['updated_at' => 'TEXT', 'nb_mises_a_jour' => 'INTEGER NOT NULL DEFAULT 0', 'demande_id' => 'INTEGER',
            // Ce que le chatbot recueille comme Claire au téléphone (SAV, commande, facture, relance).
            'nature' => 'TEXT', 'reference' => 'TEXT', 'marque_materiel' => 'TEXT', 'modele' => 'TEXT', 'numero_serie' => 'TEXT',
            'code_postal' => 'TEXT', 'urgence' => 'TEXT', 'justification_urgence' => 'TEXT', 'demande_existante' => 'TEXT',
            'preference_contact' => 'TEXT', 'page_url' => 'TEXT', 'page_title' => 'TEXT'],
        'adv_demandes' => ['commentaire' => 'TEXT', 'demande_id' => 'INTEGER', 'pieces_jointes' => 'TEXT'],
        'cso_devis' => ['commentaire' => 'TEXT', 'contact_interne' => 'TEXT'],
        'cee_leads' => ['commentaire' => 'TEXT'],
        'rep_demandes' => ['commentaire' => 'TEXT', 'email' => 'TEXT', 'departement' => 'TEXT',
            // Routage par marque / type de client / urgence (moteur ma_rep_router)
            'code_postal' => 'TEXT', 'marque_norm' => 'TEXT', 'type_client' => 'TEXT', 'type_equipement' => 'TEXT',
            'regle_id' => 'INTEGER', 'regle_libelle' => 'TEXT', 'destinataires' => 'TEXT',
            'dest_to' => 'TEXT', 'dest_cc' => 'TEXT', 'dest_sms' => 'TEXT', 'pris_at' => 'TEXT', 'nature' => 'TEXT',
            'type_interlocuteur' => 'TEXT', 'traite_par' => 'TEXT',
            // Suivi : un lien secret pour l'équipe, un autre pour le client (sa demande uniquement).
            'jeton_interne' => 'TEXT', 'jeton_client' => 'TEXT', 'pris_par' => 'TEXT', 'rappel_prevu' => 'TEXT',
            // Par où la demande est arrivée : telephone | whatsapp | chat | email.
            'canal' => 'TEXT', 'client_id' => 'INTEGER', 'equipement_id' => 'INTEGER',
            // Le client rappelle pour la même demande : relances comptées, demande liée si nouvelle.
            'nb_relances' => 'INTEGER NOT NULL DEFAULT 0', 'derniere_relance' => 'TEXT', 'demande_liee_id' => 'INTEGER'],
        // Ce que Claire a recueilli au téléphone : la fiche le garde pour la demande créée après WhatsApp.
        'rep_fiches' => ['code_postal' => 'TEXT', 'type_interlocuteur' => 'TEXT', 'nature' => 'TEXT', 'type_equipement' => 'TEXT',
            'relance_programmee_at' => 'TEXT'],
        // L'annuaire est aussi l'équipe de la plateforme : fonction, service, accès et mot de passe.
        // Champs corrigés à la main sur la fiche client : les demandes suivantes ne les écrasent plus.
        // Autres numéros (portable, fixe, standard) auxquels Claire le reconnaît aussi ; source : manuel | import.
        'rep_clients' => ['champs_corriges' => 'TEXT', 'civilite' => 'TEXT', 'autres_tels' => 'TEXT', 'source' => 'TEXT',
            // Distributeur : marques qu'il vend (codes de la liste des marques) et celle qu'il pousse en priorité.
            'marques_distribuees' => 'TEXT', 'marque_prioritaire' => 'TEXT'],
        'rep_contacts' => ['membres' => 'TEXT', 'fonction' => 'TEXT', 'service' => 'TEXT', 'acces' => 'TEXT',
            'mdp_hash' => 'TEXT', 'mdp_jeton' => 'TEXT', 'mdp_jeton_exp' => 'TEXT', 'derniere_connexion' => 'TEXT',
            'lien_jeton' => 'TEXT', 'lien_jeton_exp' => 'TEXT', 'lien_envoye_at' => 'TEXT'],
        'rep_regles' => ['natures' => 'TEXT'],
        // Pièce envoyée au client avec une réponse : son lien de suivi la lui donne (et elle seule).
        'rep_pieces' => ['envoye_client_at' => 'TEXT'],
    ];

    $present = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    $manquantes = array_diff($tables, $present);

    // Le schéma n'utilise que des CREATE ... IF NOT EXISTS : le rejouer est sans risque.
    if ($fresh || $manquantes) {
        $pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));
        $present = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    }

    // Colonnes ajoutées après la première mise en service : CREATE IF NOT EXISTS ne les pose pas.
    foreach ($colonnes as $table => $defs) {
        if (!in_array($table, $present, true)) {
            continue;
        }
        $existantes = array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name');
        foreach ($defs as $col => $type) {
            if (!in_array($col, $existantes, true)) {
                $pdo->exec("ALTER TABLE $table ADD COLUMN $col $type");
            }
        }
    }

    // Reprise de l'ancienne table de routage du chatbot vers la table commune.
    if (in_array('chat_routage', $present, true) && in_array('routage', $present, true)) {
        $pdo->exec("INSERT OR IGNORE INTO routage(scenario, cle, dest_to, dest_cc, libelle)
                    SELECT 'chatbot', lower(categorie), dest_to, COALESCE(dest_cc, ''), libelle
                    FROM chat_routage WHERE categorie IS NOT NULL AND categorie != ''");
    }

    // Toute demande a ses deux liens de suivi, y compris celles d'avant la fonctionnalité.
    if (in_array('rep_demandes', $present, true)) {
        $pdo->exec("UPDATE rep_demandes SET jeton_interne = lower(hex(randomblob(16))) WHERE jeton_interne IS NULL OR jeton_interne = ''");
        $pdo->exec("UPDATE rep_demandes SET jeton_client = lower(hex(randomblob(16))) WHERE jeton_client IS NULL OR jeton_client = ''");
        $pdo->exec("UPDATE rep_demandes SET canal = CASE WHEN source IN ('chatbot', 'chat') THEN 'chat' WHEN source IN ('email', 'adv') THEN 'email'
            WHEN source = 'whatsapp' THEN 'whatsapp' ELSE 'telephone' END WHERE canal IS NULL OR canal = ''");
    }
    $pdo->exec("INSERT OR IGNORE INTO parametres(cle, valeur) VALUES ('rep_standard_tel', '01 34 32 95 00')");
    $pdo->exec("INSERT OR IGNORE INTO parametres(cle, valeur) VALUES ('cso_boite', 'cso@multiairfrance.store')");
    // one.com bloque les envois en rafale : le scénario de relances CSO passe plusieurs
    // fois dans la matinée et n'envoie qu'un petit lot à chaque passage.
    $pdo->exec("INSERT OR IGNORE INTO parametres(cle, valeur) VALUES ('cso_relances_par_passage', '15')");
    $pdo->exec("INSERT OR IGNORE INTO parametres(cle, valeur) VALUES ('domaines_internes',
        'airwco.com,multiairfrance.fr,multiairfrance.store,abacfrance.fr')");
    // Demandes de recrutement classées « à orienter » avant l'arrivée du service RH : on les range une fois.
    $st = $pdo->prepare("SELECT valeur FROM parametres WHERE cle = 'rh_reclassees'");
    $st->execute();
    if (!$st->fetchColumn() && in_array('rep_demandes', $present, true)) {
        foreach ($pdo->query("SELECT id, resume, besoin_commercial, type_panne FROM rep_demandes WHERE service = 'AUTRE'")->fetchAll() as $x) {
            if (ma_est_rh(['resume' => implode(' ', [$x['resume'], $x['besoin_commercial'], $x['type_panne']])])) {
                $pdo->prepare("UPDATE rep_demandes SET service = 'RH' WHERE id = ?")->execute([$x['id']]);
            }
        }
        $pdo->exec("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('rh_reclassees', '1')");
    }
    // Les leads importés du Google Sheet n'étaient pas regroupés : on le fait une
    // seule fois, automatiquement, au premier chargement après le dépôt.
    $st = $pdo->prepare("SELECT valeur FROM parametres WHERE cle = 'dedup_initial'");
    $st->execute();
    if (!$st->fetchColumn()) {
        $r = ma_chat_dedup($pdo);
        $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('dedup_initial', ?)")
            ->execute([ma_now() . ' : ' . $r['fusionnes'] . ' fusionné(s), ' . $r['restants'] . ' restant(s)']);
        $pdo->prepare('INSERT INTO executions_log(date, scenario, statut, type_evenement, resume, payload) VALUES (?,?,?,?,?,?)')
            ->execute([ma_now(), 'chatbot', 'ok', 'dedup_automatique',
                $r['fusionnes'] . ' doublon(s) regroupé(s) automatiquement, ' . $r['restants'] . ' lead(s) restant(s)',
                json_encode($r, JSON_UNESCAPED_UNICODE)]);
    }
    // Un mail arrivé dans la boîte CSO sans devis correspondant a longtemps été
    // journalisé en « erreur » alors que c'est du trafic normal (mails internes,
    // réponses arrivées avant l'enregistrement du devis). On corrige l'étiquette
    // des lignes déjà écrites : rien n'est supprimé, le journal reste complet.
    $pdo->exec("UPDATE executions_log SET statut = 'info'
        WHERE type_evenement = 'reponse_non_rattachee' AND statut = 'erreur'");

    // Répondeur : annuaire et règles pré-remplis une seule fois, d'après le schéma
    // de routage SAV / finance. Ensuite, tout se modifie depuis la page.
    $pdo->exec("INSERT OR IGNORE INTO parametres(cle, valeur) VALUES ('rep_repli_email', 'cyril.mortier@airwco.com')");
    $pdo->exec("INSERT OR IGNORE INTO parametres(cle, valeur) VALUES ('rep_cc_urgence', '')");
    $st = $pdo->prepare("SELECT valeur FROM parametres WHERE cle = 'rep_routage_initial'");
    $st->execute();
    if (!$st->fetchColumn()) {
        ma_rep_routage_initial($pdo);
        $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('rep_routage_initial', ?)")->execute([ma_now()]);
    }
    // Passage des règles libres (correctifs 17-18) aux tableaux par service : on relit ce que les
    // règles faisaient, on le réécrit sous forme de tableaux. Rien ne change pour les appels.
    $st = $pdo->prepare("SELECT valeur FROM parametres WHERE cle = 'rep_routage_grilles'");
    $st->execute();
    if (!$st->fetchColumn()) {
        $pdo->exec("UPDATE rep_contacts SET role = 'finance' WHERE role = 'compta'");
        $pdo->exec("UPDATE rep_regles SET cible_role = 'finance' WHERE cible_role = 'compta'");
        // « Commercial (à définir) » n'était qu'un renvoi vers l'adresse de repli : le tableau Commerce le dit mieux.
        $pdo->exec("DELETE FROM rep_contacts WHERE role = 'commercial' AND nom = 'Commercial (à définir)'");
        ma_rep_grilles_enregistrer($pdo, ma_rep_grilles_lire($pdo));
        $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('rep_routage_grilles', ?)")->execute([ma_now()]);
    }

    // Schémas électriques → boîte Devis acquisitions (décision de Cyril, 05/11) : une fois, ensuite le tableau Commerce décide.
    $st = $pdo->prepare("SELECT valeur FROM parametres WHERE cle = 'rep_routage_schemas'");
    $st->execute();
    if (!$st->fetchColumn() && in_array('rep_regles', $present, true) && in_array('rep_contacts', $present, true)) {
        $g = ma_rep_grilles_lire($pdo);
        if (empty($g['schemas'])) {
            $q = $pdo->query("SELECT id FROM rep_contacts WHERE actif = 1 AND (lower(email) = 'devis.acquisitions@multiairfrance.fr' OR nom = 'Devis acquisitions') ORDER BY id LIMIT 1");
            if ($acqId = (int) $q->fetchColumn()) {
                $g['schemas'] = $acqId;
                ma_rep_grilles_enregistrer($pdo, $g);
            }
        }
        $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('rep_routage_schemas', ?)")->execute([ma_now()]);
    }

    // SPRX (spirale Worthington Creyssensac / Mauguière) et libellé « Schéma électrique, notices » (Cyril, 10/11) :
    // dans les listes déjà enregistrées, une fois.
    $st = $pdo->prepare("SELECT valeur FROM parametres WHERE cle = 'rep_listes_sprx'");
    $st->execute();
    if (!$st->fetchColumn() && in_array('parametres', $present, true) && in_array('rep_regles', $present, true)) {
        foreach (['rep_liste_marques' => 'worthington', 'rep_liste_natures' => 'schema_electrique'] as $cle => $code) {
            $q = $pdo->prepare('SELECT valeur FROM parametres WHERE cle = ?');
            $q->execute([$cle]);
            $liste = json_decode((string) $q->fetchColumn(), true);
            if (!is_array($liste)) {
                continue;
            }
            foreach ($liste as &$x) {
                if (is_array($x) && ma_plat($x['code'] ?? '') === $code) {
                    if ($code === 'worthington' && !in_array('sprx', ma_csv($x['mots'] ?? ''), true)) {
                        $x['mots'] = trim((string) ($x['mots'] ?? ''), ' ,') . ', sprx';
                    }
                    if ($code === 'schema_electrique' && ma_plat($x['libelle'] ?? '') === 'schema electrique') {
                        $x['libelle'] = 'Schéma électrique, notices';
                    }
                }
            }
            unset($x);
            $pdo->prepare('UPDATE parametres SET valeur = ? WHERE cle = ?')->execute([json_encode($liste, JSON_UNESCAPED_UNICODE), $cle]);
        }
        $pdo->exec("UPDATE rep_regles SET libelle = replace(libelle, 'Schéma électrique (toutes marques)', 'Schéma électrique, notices (toutes marques)') WHERE ordre = 96");
        $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('rep_listes_sprx', ?)")->execute([ma_now()]);
    }

    // Boîtes partagées : accès « ses demandes seulement » (décision de Cyril, 06/11), une fois ; ensuite « Équipe et accès » décide.
    // Pièces jointes ignorées par l'analyse des devis (catalogues, notices…) : notées « info », plus « erreur » (18/11), une fois.
    $st = $pdo->prepare("SELECT valeur FROM parametres WHERE cle = 'log_pj_info'");
    $st->execute();
    if (!$st->fetchColumn() && in_array('executions_log', $present, true) && in_array('parametres', $present, true)) {
        $n = $pdo->exec("UPDATE executions_log SET statut = 'info' WHERE type_evenement = 'piece_jointe_non_exploitable' AND statut = 'erreur'");
        $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('log_pj_info', ?)")->execute([ma_now() . ' : ' . (int) $n . ' ligne(s)']);
    }

    $st = $pdo->prepare("SELECT valeur FROM parametres WHERE cle = 'acces_boites'");
    $st->execute();
    if (!$st->fetchColumn() && in_array('rep_contacts', $present, true)) {
        $n = $pdo->exec("UPDATE rep_contacts SET acces = 'boite' WHERE role = 'boite' AND actif = 1 AND email LIKE '%@%' AND (acces IS NULL OR acces = '')");
        $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('acces_boites', ?)")->execute([ma_now() . ' : ' . (int) $n . ' boîte(s)']);
    }

    // L'équipe de la plateforme (accès, responsables de service) : posée une seule fois.
    $st = $pdo->prepare("SELECT valeur FROM parametres WHERE cle = 'equipe_initiale'");
    $st->execute();
    if (!$st->fetchColumn() && in_array('rep_contacts', $present, true)) {
        ma_equipe_initiale($pdo);
        $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('equipe_initiale', ?)")->execute([ma_now()]);
    }

    // Base clients : constituée une seule fois à partir de toutes les demandes, puis tenue à jour à chaque demande.
    $st = $pdo->prepare("SELECT valeur FROM parametres WHERE cle = 'clients_constitues'");
    $st->execute();
    $clientsAFaire = !$st->fetchColumn();

    // Les leads du chat d'avant le circuit commun deviennent des demandes, une seule fois, sans rien envoyer.
    $st = $pdo->prepare("SELECT valeur FROM parametres WHERE cle = 'chat_leads_repris'");
    $st->execute();
    if (!$st->fetchColumn() && in_array('chat_leads', $present, true)) {
        $n = ma_chat_reprise($pdo);
        $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('chat_leads_repris', ?)")->execute([ma_now() . ' : ' . $n . ' lead(s)']);
    }

    // Parc machines : constitué une seule fois à partir des demandes déjà rattachées.
    $st = $pdo->prepare("SELECT valeur FROM parametres WHERE cle = 'parc_constitue'");
    $st->execute();
    if (!$st->fetchColumn() && !$clientsAFaire && in_array('rep_equipements', $present, true)) {
        foreach ($pdo->query('SELECT id FROM rep_demandes WHERE client_id IS NOT NULL ORDER BY created_at, id')->fetchAll(PDO::FETCH_COLUMN) as $did) {
            ma_equipement_rattacher($pdo, (int) $did);
        }
        $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('parc_constitue', ?)")->execute([ma_now()]);
    }
    // Civilités : « Monsieur Mortier » noté dans une demande donne la civilité de la fiche (une seule fois).
    $st = $pdo->prepare("SELECT valeur FROM parametres WHERE cle = 'civilites_reprises'");
    $st->execute();
    if (!$st->fetchColumn() && !$clientsAFaire && in_array('rep_clients', $present, true)) {
        foreach ($pdo->query('SELECT derniere_demande_id FROM rep_clients WHERE derniere_demande_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $did) {
            ma_client_rattacher($pdo, (int) $did);
        }
        $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('civilites_reprises', ?)")->execute([ma_now()]);
    }
    if ($clientsAFaire && in_array('rep_demandes', $present, true)) {
        $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('civilites_reprises', ?)")->execute([ma_now()]);
        $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('parc_constitue', ?)")->execute([ma_now()]);
        $n = ma_clients_reprise($pdo);
        $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('clients_constitues', ?)")->execute([ma_now() . ' : ' . $n . ' demande(s) rattachée(s)']);
    }

    $pdo->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('schema_version', ?)")
        ->execute([date('Y-m-d H:i:s')]);
}

function ma_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $cfg = ma_config();
    $days = (int) ($cfg['session_days'] ?? 30);
    // Connexion par lien : la session doit tenir aussi longtemps que le cookie. Rangée à part, dans data/
    // (fermé au web), pour que le ménage des autres sites de l'hébergement ne la supprime pas avant.
    $dossier = dirname((string) ($cfg['db_path'] ?? (__DIR__ . '/data/multiair.sqlite'))) . '/sessions';
    if (!is_dir($dossier)) {
        @mkdir($dossier, 0700, true);
    }
    if (is_dir($dossier) && is_writable($dossier)) {
        session_save_path($dossier);
    }
    ini_set('session.gc_maxlifetime', (string) ($days * 86400));
    session_set_cookie_params([
        'lifetime' => $days * 86400,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('MULTIAIRSESS');
    session_start();
}

function ma_is_logged(): bool
{
    ma_session_start();
    return !empty($_SESSION['ma_auth']);
}

function ma_now(): string
{
    return date('Y-m-d H:i:s');
}

/** Normalise une date reçue de Make ou d'un import vers 'Y-m-d H:i:s'. */
function ma_date(?string $v, bool $withTime = true): ?string
{
    if ($v === null) {
        return null;
    }
    $v = trim($v);
    if ($v === '') {
        return null;
    }
    // Sheets : 1899-12-31 = valeur numérique interprétée en date -> ignorer
    if (str_starts_with($v, '1899-12-3')) {
        return null;
    }
    $formats = [
        'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d', 'd/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y',
        'd.m.Y', DATE_ATOM, 'Y-m-d\TH:i:s.v\Z', 'Y-m-d\TH:i:s\Z', 'Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s',
    ];
    foreach ($formats as $f) {
        $d = DateTime::createFromFormat($f, $v);
        if ($d instanceof DateTime && $d->format($f) === $v) {
            if (in_array($f, ['Y-m-d', 'd/m/Y', 'd.m.Y'], true)) {
                $d->setTime(0, 0, 0);
            }
            if (str_contains($f, '\Z')) {
                $d->setTimezone(new DateTimeZone(ma_config()['timezone'] ?? 'Europe/Paris'));
            }
            return $withTime ? $d->format('Y-m-d H:i:s') : $d->format('Y-m-d');
        }
    }
    $ts = strtotime($v);
    if ($ts !== false) {
        return $withTime ? date('Y-m-d H:i:s', $ts) : date('Y-m-d', $ts);
    }
    return $v;
}

/** Numéro de téléphone normalisé au format international sans + (ex : 33612345678). */
function ma_tel(?string $v): ?string
{
    if ($v === null) {
        return null;
    }
    $t = preg_replace('/[\s\.\-\(\)]/', '', (string) $v);
    if ($t === '' || $t === null) {
        return null;
    }
    $t = preg_replace('/^\+/', '', $t);
    $t = preg_replace('/^00/', '', $t);
    if (preg_match('/^0\d{9}$/', $t)) {
        $t = '33' . substr($t, 1);
    } elseif (preg_match('/^[1-9]\d{8}$/', $t)) {
        // 9 chiffres sans le 0 initial (ex : 699044092) -> France
        $t = '33' . $t;
    } elseif (preg_match('/^330\d{9}$/', $t)) {
        // 33 0 6 ... (double préfixe) -> retirer le 0
        $t = '33' . substr($t, 3);
    } elseif (preg_match('/^33033\d{9}$/', $t)) {
        $t = substr($t, 3);
    }
    return $t;
}

function ma_float($v): ?float
{
    if ($v === null || $v === '') {
        return null;
    }
    if (is_numeric($v)) {
        return (float) $v;
    }
    $s = str_replace([' ', "\u{a0}", '€', 'EUR'], '', (string) $v);
    // "1 892,04" -> 1892.04 ; "1,892.04" -> 1892.04
    if (preg_match('/,\d{1,2}$/', $s)) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } else {
        $s = str_replace(',', '', $s);
    }
    return is_numeric($s) ? (float) $s : null;
}

function ma_int($v): ?int
{
    if ($v === null || $v === '') {
        return null;
    }
    if (is_bool($v)) {
        return $v ? 1 : 0;
    }
    if (is_numeric($v)) {
        return (int) $v;
    }
    $s = strtolower(trim((string) $v));
    if (in_array($s, ['true', 'oui', 'yes', 'urgent'], true)) {
        return 1;
    }
    if (in_array($s, ['false', 'non', 'no', 'normal'], true)) {
        return 0;
    }
    // "1899-12-31 00:00" (Sheets) -> 1
    if (str_starts_with($s, '1899-12-3')) {
        return 1;
    }
    return (int) $s;
}

function ma_bool($v): bool
{
    if (is_bool($v)) {
        return $v;
    }
    $s = strtolower(trim((string) $v));
    return in_array($s, ['1', 'true', 'oui', 'yes', 'urgent'], true);
}

function ma_str($v): ?string
{
    if ($v === null) {
        return null;
    }
    if (is_array($v)) {
        return json_encode($v, JSON_UNESCAPED_UNICODE);
    }
    $s = trim((string) $v);
    return $s === '' ? null : $s;
}

/** Envoi d'un mail (SMTP si configuré, sinon mail()). Retourne true/false. */
function ma_send_mail(string $to, string $subject, string $body): bool
{
    $cfg = ma_config();
    $from = $cfg['mail_from'] ?? 'no-reply@multiairfrance.store';
    $smtp = $cfg['smtp'] ?? [];
    if (!empty($smtp['host'])) {
        return ma_send_smtp($smtp, $from, $to, $subject, $body);
    }
    $headers = "From: $from\r\nReply-To: $from\r\nContent-Type: text/plain; charset=utf-8\r\n";
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
}

/** Client SMTP minimal (AUTH LOGIN, STARTTLS ou SSL). */
function ma_send_smtp(array $s, string $from, string $to, string $subject, string $body): bool
{
    $host = $s['host'];
    $port = (int) ($s['port'] ?? 587);
    $secure = $s['secure'] ?? 'tls';
    $remote = ($secure === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
    $fp = @stream_socket_client($remote, $errno, $errstr, 15);
    if (!$fp) {
        return false;
    }
    $read = function () use ($fp) {
        $out = '';
        while (($line = fgets($fp, 515)) !== false) {
            $out .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        return $out;
    };
    $cmd = function ($c) use ($fp, $read) {
        fwrite($fp, $c . "\r\n");
        return $read();
    };
    $read();
    $cmd('EHLO multiairfrance.store');
    if ($secure === 'tls') {
        $r = $cmd('STARTTLS');
        if (!str_starts_with($r, '220')) {
            fclose($fp);
            return false;
        }
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            fclose($fp);
            return false;
        }
        $cmd('EHLO multiairfrance.store');
    }
    if (!empty($s['user'])) {
        $cmd('AUTH LOGIN');
        $cmd(base64_encode($s['user']));
        $r = $cmd(base64_encode($s['pass'] ?? ''));
        if (!str_starts_with($r, '235')) {
            fclose($fp);
            return false;
        }
    }
    $cmd('MAIL FROM:<' . $from . '>');
    $cmd('RCPT TO:<' . $to . '>');
    $r = $cmd('DATA');
    if (!str_starts_with($r, '354')) {
        fclose($fp);
        return false;
    }
    $msg = "From: $from\r\nTo: $to\r\nSubject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n"
        . "Date: " . date(DATE_RFC2822) . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n"
        . str_replace("\n.", "\n..", $body) . "\r\n.";
    $r = $cmd($msg);
    $cmd('QUIT');
    fclose($fp);
    return str_starts_with($r, '250');
}

/**
 * Crée un lead chatbot ou met à jour le lead équivalent créé dans la fenêtre de regroupement
 * (même session, ou même société + nom, ou même email, ou même téléphone, à moins de N minutes).
 * Retourne ['action' => 'created'|'merged', 'id' => int, 'nb_mises_a_jour' => int].
 */
function ma_chat_lead_upsert(PDO $db, array $d, ?int $windowMin = null): array
{
    if ($windowMin === null) {
        $st = $db->prepare("SELECT valeur FROM parametres WHERE cle = 'chat_lead_fenetre_min'");
        $st->execute();
        $windowMin = (int) ($st->fetchColumn() ?: 60);
    }
    $norm = fn($v) => mb_strtolower(trim((string) ($v ?? '')));
    $bad = ['', 'non communiqué', 'non communique', 'non renseigné', 'non renseigne', 'nc', 'n/a', '-', 'inconnu'];
    $date = $d['date'] ?? ma_now();
    $societe = $norm($d['societe'] ?? '');
    $nom = $norm($d['nom'] ?? '');
    $email = $norm($d['email'] ?? '');
    $tel = ma_tel((string) ($d['telephone'] ?? ''));
    $session = trim((string) ($d['session_id'] ?? ''));
    $since = date('Y-m-d H:i:s', strtotime($date) - $windowMin * 60);
    $until = date('Y-m-d H:i:s', strtotime($date) + $windowMin * 60);
    $conds = [];
    $args = [];
    if ($session !== '') {
        $conds[] = 'session_id = ?';
        $args[] = $session;
    }
    if (!in_array($societe, $bad, true) && !in_array($nom, $bad, true)) {
        $conds[] = '(lower(societe) = ? AND lower(nom) = ?)';
        array_push($args, $societe, $nom);
    } elseif (!in_array($societe, $bad, true)) {
        $conds[] = 'lower(societe) = ?';
        $args[] = $societe;
    }
    if (!in_array($email, $bad, true) && str_contains($email, '@')) {
        $conds[] = 'lower(email) = ?';
        $args[] = $email;
    }
    if ($tel !== null && strlen($tel) >= 9) {
        $conds[] = 'telephone = ?';
        $args[] = $tel;
    }
    $existing = null;
    if ($conds) {
        $sql = 'SELECT * FROM chat_leads WHERE (' . implode(' OR ', $conds) . ') AND COALESCE(updated_at, date) >= ? AND date <= ? ORDER BY date DESC, id DESC LIMIT 1';
        $st = $db->prepare($sql);
        $st->execute(array_merge($args, [$since, $until]));
        $existing = $st->fetch() ?: null;
    }
    $cols = array_column($db->query('PRAGMA table_info(chat_leads)')->fetchAll(), 'name');
    $row = [];
    foreach ($cols as $c) {
        if ($c !== 'id' && array_key_exists($c, $d)) {
            $row[$c] = is_string($d[$c]) ? trim($d[$c]) : $d[$c];
        }
    }
    if ($tel !== null) {
        $row['telephone'] = $tel;
    }
    if ($existing) {
        // Fusion : on garde la date du premier contact, on prend les nouvelles valeurs non vides
        $upd = [];
        foreach ($row as $c => $v) {
            if (in_array($c, ['date', 'suivi', 'commentaire', 'nb_mises_a_jour', 'updated_at'], true)) {
                continue;
            }
            $vs = $norm($v);
            if ($vs === '' || (in_array($vs, $bad, true) && !in_array($norm($existing[$c] ?? ''), $bad, true))) {
                continue;
            }
            if ((string) $v !== (string) ($existing[$c] ?? '')) {
                $upd[$c] = $v;
            }
        }
        $upd['updated_at'] = max((string) $date, (string) ($existing['updated_at'] ?? ''));
        $upd['nb_mises_a_jour'] = (int) $existing['nb_mises_a_jour'] + 1;
        $set = implode(',', array_map(fn($k) => "$k = ?", array_keys($upd)));
        $vals = array_values($upd);
        $vals[] = $existing['id'];
        $db->prepare("UPDATE chat_leads SET $set WHERE id = ?")->execute($vals);
        return ['action' => 'merged', 'id' => (int) $existing['id'], 'nb_mises_a_jour' => $upd['nb_mises_a_jour']];
    }
    $row['date'] = $date;
    $row['nb_mises_a_jour'] = 0;
    $keys = array_keys($row);
    $db->prepare('INSERT INTO chat_leads (' . implode(',', $keys) . ') VALUES (' . implode(',', array_fill(0, count($keys), '?')) . ')')->execute(array_values($row));
    return ['action' => 'created', 'id' => (int) $db->lastInsertId(), 'nb_mises_a_jour' => 0];
}

/** Résout les destinataires d'un scénario pour une clé (avec repli paramétré). */
function ma_routage(PDO $db, string $scenario, ?string $cle): array
{
    $cle = trim((string) $cle);
    $r = null;
    if ($cle !== '') {
        $st = $db->prepare('SELECT * FROM routage WHERE scenario = ? AND cle = ? COLLATE NOCASE');
        $st->execute([$scenario, $cle]);
        $r = $st->fetch() ?: null;
    }
    if (!$r) {
        $st = $db->prepare("SELECT * FROM routage WHERE scenario = ? AND cle IN ('autre', 'AUTRE', 'defaut', 'DEFAUT') LIMIT 1");
        $st->execute([$scenario]);
        $r = $st->fetch() ?: null;
    }
    $params = $db->query('SELECT cle, valeur FROM parametres')->fetchAll(PDO::FETCH_KEY_PAIR);
    $fb = $params['routage_fallback_email'] ?? 'cyril.mortier@airwco.com';
    return [
        'trouve' => (bool) $r && strcasecmp((string) $r['cle'], $cle) === 0,
        'cle' => $cle,
        'dest_to' => ($r && $r['dest_to']) ? $r['dest_to'] : $fb,
        'dest_cc' => ($r && $r['dest_cc'] !== null && $r['dest_cc'] !== '') ? $r['dest_cc'] : ($scenario === 'chatbot' ? $fb : ''),
        'dest_libelle' => ($r && $r['libelle']) ? $r['libelle'] : ($params['routage_fallback_libelle'] ?? 'Non classe'),
    ];
}

/** Deux leads désignent-ils le même contact, à l'intérieur de la fenêtre de regroupement ? */
/**
 * Découpe une liste d'adresses (séparées par ; ou ,) en tableau [minuscule => adresse].
 */
function ma_liste_emails(?string $brut): array
{
    $out = [];
    foreach (preg_split('/[;,]+/', (string) $brut) ?: [] as $p) {
        $p = trim($p);
        if ($p !== '' && filter_var($p, FILTER_VALIDATE_EMAIL)) {
            $out[strtolower($p)] = $p;
        }
    }
    return $out;
}

/**
 * Destinataires d'une relance : elle reprend la distribution du mail d'origine.
 * En « à » : le destinataire du devis (le client). En « copie » : la boîte CSO,
 * le commercial qui a fait le devis et les autres copies du mail d'origine.
 * La réponse du client revient au commercial grâce au Répondre-à.
 */
/** Domaines de la maison (MultiAir, Airwco, Abac…), lus depuis les paramètres. */
function ma_domaines_internes(?PDO $db = null): array
{
    $defaut = 'airwco.com,multiairfrance.fr,multiairfrance.store,abacfrance.fr';
    $brut = $defaut;
    if ($db) {
        $st = $db->prepare("SELECT valeur FROM parametres WHERE cle = 'domaines_internes'");
        $st->execute();
        $brut = (string) ($st->fetchColumn() ?: $defaut);
    }
    return array_values(array_filter(array_map('trim', explode(',', $brut)), fn($d) => $d !== ''));
}

/** Vrai si l'adresse appartient à l'un des domaines de la maison. */
function ma_est_interne(?string $email, array $internes): bool
{
    $email = strtolower(trim((string) $email));
    foreach ($internes as $dom) {
        if ($email !== '' && str_ends_with($email, '@' . strtolower($dom))) {
            return true;
        }
    }
    return false;
}

/**
 * Avis de non-remise et réponses automatiques (absence, accusé) : jamais une demande, jamais de réponse.
 * Sinon un accusé de réception qui rebondit crée une demande dont l'accusé rebondit à son tour
 * (boucle du 05/11 : postmaster@acs-nantes.com, demandes 115 à 119).
 */
function ma_email_rebond(?string $email, ?string $sujet = null, ?string $nom = null): bool
{
    $local = strtolower(trim((string) strstr(trim((string) $email), '@', true)));
    if (preg_match('/^(postmaster|mailer-daemon|mail-daemon|maildaemon|double-bounce)(\+.*)?$|^bounces?([+._-].*)?$/', $local)) {
        return true;
    }
    if (preg_match('/^mail delivery (system|subsystem)|^microsoft outlook$/', ma_plat($nom))) {
        return true;
    }
    return (bool) preg_match('/^\s*(undeliverable|undelivered|non remis|non distribu|delivery status notification|delivery failure|delivery has failed'
        . '|mail delivery failed|returned mail|failure notice|echec de (la )?(remise|distribution)|message non (remis|distribu)'
        . '|reponse automatique|automatic reply|auto[- ]?reply|absent du bureau|out of office)/u', ma_plat($sujet));
}

/** Adresse à laquelle on n'écrit jamais : avis de non-remise ou « ne pas répondre ». */
function ma_email_sans_reponse(?string $email): bool
{
    $local = strtolower(trim((string) strstr(trim((string) $email), '@', true)));
    return ma_email_rebond($email) || (bool) preg_match('/^(no-?reply|do-?not-?reply|ne-?pas-?repondre|nepasrepondre)([+._-].*)?$/', $local);
}

/** Ne garde que les adresses extérieures à la maison. */
function ma_emails_externes(array $emails, array $internes): array
{
    return array_filter($emails, fn($e) => !ma_est_interne($e, $internes));
}

/**
 * Destinataires d'une relance CSO.
 *
 * Le client seul en « À », la boîte cso@ seule en copie. Les collègues présents
 * dans l'en-tête du mail d'origine (commercial, personnes en copie) sont écartés :
 * la relance part vers l'extérieur, et c'est la boîte cso@ — dépouillée dans cette
 * page — qui reçoit la réponse. Si le champ « À » du mail d'origine était une
 * adresse de la maison (offre envoyée en interne puis transférée), on retombe sur
 * les adresses externes en copie, puis sur l'adresse client lue dans le PDF.
 */
function ma_destinataires_relance(array $devis, ?string $boiteCso = null, array $internes = []): array
{
    $to = ma_emails_externes(ma_liste_emails($devis['destinataire_email'] ?? null), $internes);
    if (!$to) {
        $to = ma_emails_externes(ma_liste_emails($devis['copies_email'] ?? null), $internes);
    }
    if (!$to) {
        $to = ma_emails_externes(ma_liste_emails($devis['email_client'] ?? null), $internes);
    }
    $cc = ma_liste_emails($boiteCso);
    foreach ($to as $k => $_) {
        unset($cc[$k]);
    }
    return ['to' => implode(';', array_values($to)), 'cc' => implode(';', array_values($cc))];
}

/**
 * Modèles des mails de relance CSO. Stockés dans la table parametres
 * (relance_1_objet / relance_1_texte, …) pour être lisibles et modifiables
 * depuis la page ; le scénario Make se contente d'envoyer ce que l'API rend.
 * Champs disponibles : {contact} {client} {n_offre} {date_offre}
 * {validite_offre} {montant_ht} {commercial}
 */
function ma_relance_modeles(PDO $db): array
{
    $signature = "\n\nBien cordialement,\n\n{commercial}\nService Commercial MultiAir France\n"
        . "Worthington Creyssensac - Mauguière - Pneumatech - ABAC\n01 34 32 95 00";
    $entete = "Bonjour {contact},\n\nOffre n° {n_offre} du {date_offre} - {montant_ht} € HT"
        . " - valable jusqu'au {validite_offre}.\n\n";
    $defauts = [
        1 => ['objet' => "Votre offre de prix n° {n_offre}",
            'texte' => $entete . "Je me permets de m'assurer que cette offre vous est bien parvenue et qu'elle "
                . "correspond à votre demande. Si un point mérite d'être ajusté, référence, quantité ou délai, "
                . "dites-le nous et nous la reprendrons." . $signature],
        2 => ['objet' => "Suivi de votre offre n° {n_offre}",
            'texte' => $entete . "Avez-vous pu l'examiner ? Si le délai d'approvisionnement ou le montant posent "
                . "question, nous pouvons regarder ensemble les alternatives possibles sur certaines références." . $signature],
        3 => ['objet' => "Validité de votre offre n° {n_offre}",
            'texte' => $entete . "Passé la date de validité, les tarifs devront être reconsidérés. Si le projet est "
                . "toujours d'actualité, un simple retour de votre part suffit pour enclencher la commande. S'il ne "
                . "l'est plus, dites-le nous également : nous clôturerons le dossier sans vous relancer davantage." . $signature],
    ];
    $params = $db->query('SELECT cle, valeur FROM parametres')->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($defauts as $n => $d) {
        foreach (['objet', 'texte'] as $champ) {
            $v = $params["relance_{$n}_{$champ}"] ?? '';
            if (trim((string) $v) !== '') {
                $defauts[$n][$champ] = (string) $v;
            }
        }
    }
    return $defauts;
}

/**
 * Remplace les champs d'un modèle de relance par les valeurs du devis.
 */
function ma_relance_rendu(array $devis, array $modele): array
{
    $date = fn(?string $d) => $d ? date('d/m/Y', strtotime($d)) : '';
    $nom = $devis['commercial'] ? ucwords(str_replace('.', ' ', explode('@', (string) $devis['commercial'])[0])) : '';
    // « AR DE COMMANDE », « SERVICE ACHATS »… ne sont pas des noms : on écrit simplement « Bonjour, »
    $contact = trim((string) ($devis['contact_client'] ?? ''));
    if (preg_match('/^(ar de commande|service achats?|achats?|adv|commande|contact)$/i', $contact)) {
        $contact = '';
    }
    $champs = [
        '{contact}' => $contact,
        '{client}' => (string) ($devis['client'] ?? ''),
        '{n_offre}' => (string) ($devis['n_offre'] ?? ''),
        '{date_offre}' => $date($devis['date_offre'] ?? null),
        '{validite_offre}' => $date($devis['validite_offre'] ?? null),
        '{montant_ht}' => number_format((float) ($devis['montant_ht'] ?? 0), 2, ',', ' '),
        '{commercial}' => $nom,
    ];
    $propre = fn(string $t) => str_replace(['Bonjour ,', 'Bonjour  ,'], 'Bonjour,', strtr($t, $champs));
    return ['objet' => $propre($modele['objet']), 'texte' => $propre($modele['texte'])];
}

/**
 * Relances programmées : pour chaque devis encore ouvert, la prochaine relance
 * à envoyer, sa date, ses destinataires et le mail tel qu'il partira.
 * $seulementDues limite aux relances dont la date est atteinte (le scénario Make).
 */
function ma_relances_planifiees(PDO $db, bool $seulementDues = true, bool $inclureEcart = false): array
{
    $today = date('Y-m-d');
    $st = $db->prepare("SELECT valeur FROM parametres WHERE cle = 'cso_boite'");
    $st->execute();
    $boiteCso = (string) ($st->fetchColumn() ?: 'cso@multiairfrance.store');
    $internes = ma_domaines_internes($db);
    $modeles = ma_relance_modeles($db);
    $colonnes = [1 => 'relance_1_j3', 2 => 'relance_2_j7', 3 => 'relance_3_j15'];
    $out = [];
    $rows = $db->query("SELECT * FROM cso_devis WHERE statut IN ('En attente','Relance 1','Relance 2')
        ORDER BY date_traitement")->fetchAll();
    foreach ($rows as $r) {
        $num = (int) $r['relances_envoyees'] + 1;
        if ($num > 3 || empty($r[$colonnes[$num]])) {
            continue;
        }
        $datePrevue = (string) $r[$colonnes[$num]];
        $due = $datePrevue <= $today;
        if ($seulementDues && !$due) {
            continue;
        }
        if (($r['controle_coherence'] ?? '') === 'ECART' && !$inclureEcart) {
            continue;
        }
        $dest = ma_destinataires_relance($r, $boiteCso, $internes);
        // Aucune adresse client exploitable : la relance est injouable. On l'ecarte de
        // la liste envoyee a Make — qui echouerait sur un destinataire vide — mais on
        // la garde dans l'apercu de la page, signalee, pour qu'elle soit corrigee.
        if ($dest['to'] === '') {
            if ($seulementDues) {
                continue;
            }
            $r['sans_destinataire'] = 1;
        }
        $mail = ma_relance_rendu($r, $modeles[$num]);
        $r['relance_due'] = $num;
        $r['date_prevue'] = $datePrevue;
        $r['due'] = $due ? 1 : 0;
        $r['email_relance'] = $dest['to'];
        $r['cc_relance'] = $dest['cc'];
        // « Repondre a » porte les deux adresses : le client qui clique sur Repondre
        // ecrit d'un seul geste a la boite cso@ — que Make depouille pour mettre le
        // statut du devis a jour — et au commercial, qui recoit ainsi le mail et ses
        // pieces jointes (bon de commande) directement dans sa boite.
        // Virgule et non point-virgule : « Reply-To » est un en-tete de message,
        // et la RFC 5322 y separe les adresses par des virgules.
        $r['repondre_a'] = implode(', ', array_values(
            ma_liste_emails($boiteCso) + ma_liste_emails($r['commercial'] ?? null)
        ));
        $r['objet_relance'] = $mail['objet'];
        $r['texte_relance'] = $mail['texte'];
        $r['commercial_nom'] = $r['commercial'] ? ucwords(str_replace('.', ' ', explode('@', (string) $r['commercial'])[0])) : '';
        $out[] = $r;
    }
    usort($out, fn($a, $b) => [$a['date_prevue'], $a['n_offre']] <=> [$b['date_prevue'], $b['n_offre']]);
    return $out;
}

function ma_chat_meme_lead(array $a, array $b, int $windowMin): bool
{
    $norm = fn($v) => mb_strtolower(trim((string) ($v ?? '')));
    $bad = ['', 'non communiqué', 'non communique', 'non renseigné', 'non renseigne', 'nc', 'n/a', '-', 'inconnu'];
    // Fenêtre : on compare la date du candidat à la dernière activité du lead conservé.
    $ref = max((string) $a['date'], (string) ($a['updated_at'] ?? ''));
    if (abs(strtotime((string) $b['date']) - strtotime($ref)) > $windowMin * 60) {
        return false;
    }
    $sa = trim((string) ($a['session_id'] ?? ''));
    $sb = trim((string) ($b['session_id'] ?? ''));
    if ($sa !== '' && $sa === $sb) {
        return true;
    }
    $ea = $norm($a['email'] ?? ''); $eb = $norm($b['email'] ?? '');
    if (!in_array($ea, $bad, true) && str_contains($ea, '@') && $ea === $eb) {
        return true;
    }
    $ta = ma_tel((string) ($a['telephone'] ?? '')); $tb = ma_tel((string) ($b['telephone'] ?? ''));
    if ($ta !== null && strlen($ta) >= 9 && $ta === $tb) {
        return true;
    }
    $ca = $norm($a['societe'] ?? ''); $cb = $norm($b['societe'] ?? '');
    $na = $norm($a['nom'] ?? ''); $nb = $norm($b['nom'] ?? '');
    if (!in_array($ca, $bad, true) && $ca === $cb) {
        if (!in_array($na, $bad, true) && $na === $nb) {
            return true;
        }
        if (in_array($na, $bad, true) && in_array($nb, $bad, true)) {
            return true;
        }
    }
    return false;
}

/**
 * Regroupe les doublons déjà présents dans la table (import historique, ou leads reçus
 * avant la mise en place du regroupement). Conserve le lead le plus ancien et son suivi
 * commercial, complète ses champs vides avec ceux des doublons, puis supprime ces derniers.
 */
function ma_chat_dedup(PDO $db, ?int $windowMin = null): array
{
    if ($windowMin === null) {
        $st = $db->prepare("SELECT valeur FROM parametres WHERE cle = 'chat_lead_fenetre_min'");
        $st->execute();
        $windowMin = (int) ($st->fetchColumn() ?: 60);
    }
    $norm = fn($v) => mb_strtolower(trim((string) ($v ?? '')));
    $bad = ['', 'non communiqué', 'non communique', 'non renseigné', 'non renseigne', 'nc', 'n/a', '-', 'inconnu'];
    $rows = $db->query('SELECT * FROM chat_leads ORDER BY date, id')->fetchAll();
    $gardes = [];
    $aSupprimer = [];
    $fusions = [];
    foreach ($rows as $r) {
        $cible = null;
        foreach ($gardes as $i => $g) {
            if (ma_chat_meme_lead($g, $r, $windowMin)) {
                $cible = $i;
                break;
            }
        }
        if ($cible === null) {
            $gardes[] = $r;
            continue;
        }
        $g = $gardes[$cible];
        foreach ($r as $c => $v) {
            if (in_array($c, ['id', 'date', 'suivi', 'commentaire', 'nb_mises_a_jour', 'updated_at'], true)) {
                continue;
            }
            $vs = $norm($v);
            if ($vs === '' || in_array($vs, $bad, true)) {
                continue;
            }
            // Le doublon, plus récent, porte l'information la plus à jour.
            $g[$c] = $v;
        }
        if (($g['suivi'] ?? 'nouveau') === 'nouveau' && ($r['suivi'] ?? 'nouveau') !== 'nouveau') {
            $g['suivi'] = $r['suivi'];
        }
        if (empty($g['commentaire']) && !empty($r['commentaire'])) {
            $g['commentaire'] = $r['commentaire'];
        }
        $g['updated_at'] = max((string) $r['date'], (string) ($g['updated_at'] ?? ''));
        $g['nb_mises_a_jour'] = (int) ($g['nb_mises_a_jour'] ?? 0) + 1;
        $gardes[$cible] = $g;
        $aSupprimer[] = (int) $r['id'];
        $fusions[(int) $g['id']] = true;
    }
    if (!$aSupprimer) {
        return ['fusionnes' => 0, 'restants' => count($rows), 'leads_touches' => 0];
    }
    $db->beginTransaction();
    foreach ($gardes as $g) {
        if (!isset($fusions[(int) $g['id']])) {
            continue;
        }
        $data = $g;
        $id = (int) $data['id'];
        unset($data['id']);
        $set = implode(',', array_map(fn($k) => "$k = ?", array_keys($data)));
        $vals = array_values($data);
        $vals[] = $id;
        $db->prepare("UPDATE chat_leads SET $set WHERE id = ?")->execute($vals);
    }
    $db->prepare('DELETE FROM chat_leads WHERE id IN (' . implode(',', array_fill(0, count($aSupprimer), '?')) . ')')
        ->execute($aSupprimer);
    $db->commit();
    return ['fusionnes' => count($aSupprimer), 'restants' => count($rows) - count($aSupprimer), 'leads_touches' => count($fusions)];
}

// ======================================================================== Répondeur : routage
//
// Chaque demande (SAV, finance, commercial) est orientée selon trois critères — la marque,
// le type de client (direct ou distributeur) et l'urgence — complétés du service et, pour
// ABAC, du type d'équipement. Les règles sont évaluées dans l'ordre ; la première qui
// correspond désigne un rôle (RSO, CTA, back-office…) ou des personnes de l'annuaire.

/** Minuscules sans accents, pour comparer des libellés saisis librement. */
function ma_plat(?string $s): string
{
    $s = mb_strtolower(trim((string) $s));
    return strtr($s, ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c']);
}

/** Liste « a, b ;c » → ['a', 'b', 'c'] en minuscules sans accents. */
function ma_csv(?string $s): array
{
    return array_values(array_filter(array_map('ma_plat', preg_split('/[,;]+/', (string) $s) ?: []), fn($x) => $x !== ''));
}

/**
 * Listes paramétrables du routage : marques, natures de demande, rôles de l'annuaire.
 * Chaque liste se modifie depuis la page (paramètres rep_liste_*, en JSON) ; à défaut,
 * on part des valeurs ci-dessous. « mots » : mots-clés qui permettent de reconnaître
 * l'élément dans un texte libre. Pour une nature, « devis+piece » exige les deux mots.
 */
function ma_rep_listes(PDO $db): array
{
    $defauts = [
        'marques' => [
            ['code' => 'worthington', 'libelle' => 'Worthington Creyssensac', 'mots' => 'worthington, creyssensac, rollair, rlr, dixair, dnx, decibair, snx, pixair, pxr, blocair, sprx'],
            ['code' => 'mauguiere', 'libelle' => 'Mauguière', 'mots' => 'mauguiere, mav, mrl'],
            ['code' => 'abac', 'libelle' => 'ABAC', 'mots' => 'abac, genesis, formula, cross'],
            ['code' => 'pneumatech', 'libelle' => 'Pneumatech', 'mots' => 'pneumatech'],
            ['code' => 'ovity', 'libelle' => 'OVITY (acquisition)', 'mots' => 'ovity'],
            ['code' => 'fitec', 'libelle' => 'FITEC (acquisition)', 'mots' => 'fitec'],
        ],
        'natures' => [
            ['code' => 'commande_pieces', 'libelle' => 'Pièces : commande ou suivi de livraison',
                'mots' => 'commande+piece, livraison+piece, suivi+piece, commande+kit, commande+filtre, commande+huile'],
            ['code' => 'devis_pieces', 'libelle' => 'Devis pièces détachées ou SAV (réparation, entretien)',
                'mots' => 'devis+piece, devis+kit, devis+filtre, devis+entretien, devis+sav, devis+reparation, prix+piece'],
            ['code' => 'commande_equipement', 'libelle' => 'Équipement : commande ou suivi de livraison',
                'mots' => 'commande+compresseur, livraison+compresseur, suivi+compresseur, commande+secheur, commande+equipement, livraison+equipement'],
            ['code' => 'devis_equipement', 'libelle' => 'Devis équipement neuf',
                'mots' => 'devis+compresseur, devis+secheur, devis+equipement, prix+compresseur, devis+materiel'],
            ['code' => 'schema_electrique', 'libelle' => 'Schéma électrique, notices', 'mots' => 'schema+electrique, plan+electrique, schema+cablage'],
            ['code' => 'autre', 'libelle' => 'Autre demande commerciale', 'mots' => ''],
        ],
        // Chaque rôle appartient à un seul service : les équipes finance, SAV et commerce sont distinctes.
        'roles' => [
            ['code' => 'finance', 'libelle' => 'Finance', 'mots' => 'finance'],
            ['code' => 'backoffice', 'libelle' => 'Back-office support', 'mots' => 'sav'],
            ['code' => 'rso', 'libelle' => 'RSO (terrain)', 'mots' => 'sav'],
            ['code' => 'cta', 'libelle' => 'CTA ABAC (agent externe)', 'mots' => 'sav'],
            ['code' => 'boite', 'libelle' => 'Boîte partagée', 'mots' => 'commerce'],
            ['code' => 'direct_projet', 'libelle' => 'Direct / Projet', 'mots' => 'commerce'],
        ],
    ];
    $params = $db->query("SELECT cle, valeur FROM parametres WHERE cle LIKE 'rep_liste_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
    $out = [];
    foreach ($defauts as $cle => $def) {
        $v = json_decode((string) ($params['rep_liste_' . $cle] ?? ''), true);
        $v = is_array($v) ? array_values(array_filter($v, fn($x) => is_array($x) && trim((string) ($x['code'] ?? '')) !== '')) : [];
        $out[$cle] = $v ?: $def;
    }
    // Nature ajoutée le 05/11 : présente même dans une liste déjà personnalisée.
    if (!in_array('schema_electrique', array_map(fn($x) => ma_plat($x['code']), $out['natures']), true)) {
        $schema = array_values(array_filter($defauts['natures'], fn($x) => $x['code'] === 'schema_electrique'))[0];
        array_splice($out['natures'], max(0, count($out['natures']) - 1), 0, [$schema]);
    }
    return $out;
}

/** Un mot-clé est présent en début de mot (« mav » reconnaît « MAVD 151 », pas « amave »). */
function ma_mot_present(string $texte, string $mot): bool
{
    $mot = ma_plat($mot);
    return $mot !== '' && preg_match('/(^|[^a-z0-9])' . preg_quote($mot, '/') . '/', $texte) === 1;
}

/** Marque normalisée (code de la liste des marques), 'autre' si inconnue, '' si non renseignée. */
function ma_rep_marque(?string $marque, ?string $modele = null, ?array $marques = null): string
{
    $marques ??= ma_rep_listes(ma_db())['marques'];
    $codes = array_map(fn($x) => ma_plat($x['code']), $marques);
    $m = ma_plat($marque);
    if ($m !== '' && in_array($m, $codes, true)) {
        return $m;
    }
    // La marque dite, puis le modèle : les gammes reconnaissables trahissent la marque.
    foreach ([$m, ma_plat($modele)] as $texte) {
        if ($texte === '') {
            continue;
        }
        foreach ($marques as $x) {
            foreach (ma_csv($x['mots'] ?? '') as $mot) {
                if (ma_mot_present($texte, $mot)) {
                    return ma_plat($x['code']);
                }
            }
        }
    }
    // Gammes Mauguière à piston (ME 30, MT 50, MN, MPS, MF) : préfixe court suivi d'un nombre, sur le modèle
    // seulement et quand aucune marque n'est dite (« Metabo » ou « Mecafer » ne doivent pas devenir Mauguière).
    if ($m === '' && in_array('mauguiere', $codes, true) && preg_match('/(^|[^a-z0-9])(me|mt|mn|mps|mf)[ -]?\\d/', ma_plat($modele))) {
        return 'mauguiere';
    }
    return $m === '' ? '' : 'autre';
}

/** Nature de la demande : le code transmis par Claire, sinon déduit des mots de la demande. */
function ma_rep_nature(array $d, array $natures): string
{
    $codes = array_map(fn($x) => ma_plat($x['code']), $natures);
    // Schéma électrique ou notice : leur boîte, même si Claire a classé la demande en pièces ou en équipement.
    if (in_array('schema_electrique', $codes, true) && ma_demande_doc_acquisitions(implode(' ', [$d['besoin_commercial'] ?? '',
        $d['besoin_resume'] ?? '', $d['resume'] ?? '', $d['message_client'] ?? '', $d['type_panne'] ?? '']), ma_rep_service($d['service'] ?? null) === 'sav')) {
        return 'schema_electrique';
    }
    $dit = ma_plat($d['nature'] ?? $d['type_demande'] ?? null);
    if ($dit !== '' && in_array($dit, $codes, true)) {
        return $dit;
    }
    $texte = ma_plat(implode(' ', [$d['nature'] ?? '', $d['besoin_commercial'] ?? '', $d['resume'] ?? '']));
    if (trim($texte) === '') {
        return '';
    }
    foreach ($natures as $x) {
        foreach (ma_csv($x['mots'] ?? '') as $groupe) {
            $tous = array_filter(array_map('trim', explode('+', $groupe)));
            if ($tous && count(array_filter($tous, fn($mot) => ma_mot_present($texte, $mot))) === count($tous)) {
                return ma_plat($x['code']);
            }
        }
    }
    return '';
}

/** direct | distributeur. Un compte distributeur retrouvé vaut preuve. */
function ma_rep_type_client(array $d): string
{
    $t = ma_plat($d['type_client'] ?? $d['type_interlocuteur'] ?? null);
    if (str_contains($t, 'distri') || str_contains($t, 'revend') || trim((string) ($d['compte_distributeur'] ?? '')) !== '') {
        return 'distributeur';
    }
    return 'direct';
}

/** Département à partir du code postal du site (ou d'un département déjà donné). */
function ma_departement(?string $codePostal, ?string $departement = null): ?string
{
    $dep = strtoupper(trim((string) $departement));
    if (preg_match('/^(2A|2B)$/', $dep)) {
        return $dep;
    }
    if (preg_match('/^\d{1,3}$/', $dep)) {
        return str_pad($dep, 2, '0', STR_PAD_LEFT);
    }
    $cp = preg_replace('/\D/', '', (string) $codePostal);
    if (strlen($cp) === 4) {
        $cp = '0' . $cp;                    // 1000 → 01000
    }
    if (strlen($cp) !== 5) {
        return null;
    }
    if (str_starts_with($cp, '97') || str_starts_with($cp, '98')) {
        return substr($cp, 0, 3);
    }
    if (str_starts_with($cp, '20')) {
        return ((int) $cp < 20200) ? '2A' : '2B';
    }
    return substr($cp, 0, 2);
}

/** Portable au format international pour l'envoi de SMS (+33612345678), sinon null. */
function ma_mobile_sms(?string $tel): ?string
{
    $t = ma_tel($tel);
    if (!$t) {
        return null;
    }
    // En France, seuls les 06 et 07 reçoivent des SMS ; l'étranger est accepté tel quel.
    if (str_starts_with($t, '33') && !preg_match('/^33[67]\d{8}$/', $t)) {
        return null;
    }
    return '+' . $t;
}

function ma_rep_urgent(array $d): bool
{
    return ma_bool($d['urgence'] ?? false) || strtoupper(trim((string) ($d['priorite'] ?? ''))) === 'URGENT';
}

/** Service normalisé : sav | commercial | finance | autre. */
function ma_rep_service(?string $s): string
{
    $s = ma_plat($s);
    return ['sav' => 'sav', 'technique' => 'sav', 'commercial' => 'commercial', 'finance' => 'finance', 'rh' => 'rh'][$s] ?? ($s ?: 'autre');
}

/** Une règle s'applique-t-elle à ces critères (déjà normalisés) ? Un critère vide vaut « tous ». */
function ma_rep_regle_correspond(array $r, array $c): bool
{
    $s = ma_csv($r['service'] ?? null);
    $m = ma_csv($r['marques'] ?? null);
    $n = ma_csv($r['natures'] ?? null);
    $equip = (string) ($c['equip'] ?? '');
    return (!$s || in_array($c['service'], $s, true))
        && (!$m || in_array(($c['marque'] ?? '') === '' ? 'autre' : $c['marque'], $m, true))
        // Nature non reconnue : « autre », pour tomber sur la règle générale plutôt que nulle part.
        && (!$n || in_array(($c['nature'] ?? '') === '' ? 'autre' : $c['nature'], $n, true))
        && (trim((string) ($r['type_client'] ?? '')) === '' || ma_plat($r['type_client']) === ($c['type_client'] ?? 'direct'))
        && (trim((string) ($r['urgence'] ?? '')) === '' || (ma_plat($r['urgence']) === 'oui') === (bool) ($c['urgent'] ?? false))
        // Équipement non précisé : on le traite comme « autre » plutôt que de perdre la demande.
        && (trim((string) ($r['type_equipement'] ?? '')) === '' || ma_plat($r['type_equipement']) === ($equip ?: 'autre'));
}

/**
 * Destinataires d'une demande du répondeur.
 *
 * Retourne la règle retenue, les personnes désignées, les adresses (to, cc), les portables
 * pour le SMS, et le contenu prêt à envoyer (objet, corps HTML, texte du SMS). Rien n'est
 * écrit en base : la même fonction sert à la création d'une demande et au simulateur.
 */
/** « Inconnue », « ne sait pas », « ? » : la marque n'est pas dite (et non une autre marque, comme Kaeser). */
function ma_rep_marque_inconnue(?string $m): bool
{
    $t = trim(preg_replace('/[^a-z ]/', ' ', ma_plat($m)));
    return $t === '' || (bool) preg_match('/^(inconnue?|ne sai[st] pas|nsp|non (precisee?|communiquee?|renseignee?|indiquee?)|pas (precisee?|de marque)|aucune|sans|a preciser|na)$/', $t);
}

/**
 * Marque non dite : on essaie de la savoir avant d'envoyer la demande, plutôt que de la laisser partir par défaut.
 * Dans l'ordre : le texte de la demande (modèle ou marque cités), puis ce que l'on sait du client (au SAV d'abord ses
 * machines, au commerce d'abord les marques qu'il distribue : marque prioritaire, ou sa seule marque ; fichier des
 * distributeurs), puis le nom de la société (« Pneumatech »). Rend [code, raison] ou ['', ''] si rien de sûr.
 */
function ma_rep_marque_deduite(PDO $db, array $d, string $service, array $marques): array
{
    $noms = array_column($marques, 'libelle', 'code');
    // 1. Le texte : une marque ou une gamme citée (« ROLLAIR », « Genesis »…), sauf les mots trop courants.
    $sures = array_map(fn($x) => ['code' => $x['code'], 'mots' => implode(',', array_filter(ma_csv($x['mots'] ?? ''),
        fn($m) => !in_array(ma_plat($m), ['cross', 'formula'], true)))], $marques);
    foreach (['modele', 'resume', 'type_panne', 'besoin_commercial', 'description', 'numero_serie'] as $k) {
        $t = trim((string) ($d[$k] ?? ''));
        if ($t !== '' && ($m = ma_rep_marque($t, null, $sures)) !== '' && $m !== 'autre') {
            return [$m, ($k === 'modele' ? 'modèle « ' . $t . ' »' : 'citée dans la demande')];
        }
    }
    // 2. Le client : sa fiche (par son numéro ou son e-mail), ses machines, les marques qu'il distribue.
    $tel = ma_tel_cle($d['tel'] ?? $d['telephone'] ?? null);
    $email = str_contains((string) ($d['email'] ?? ''), '@') ? mb_strtolower(trim((string) $d['email'])) : null;
    $c = $tel ? ma_client_par_tel($db, $tel) : null;
    if (!$c && $email) {
        $q = $db->prepare('SELECT * FROM rep_clients WHERE lower(email) = ? ORDER BY id LIMIT 1');
        $q->execute([$email]);
        $c = $q->fetch() ?: null;
    }
    $machines = [];
    if ($c) {
        $q = $db->prepare('SELECT marque, modele FROM rep_equipements WHERE client_id = ? AND actif = 1');
        $q->execute([$c['id']]);
        foreach ($q->fetchAll() as $x) {
            $m = ma_rep_marque($x['marque'], $x['modele'], $marques);
            if ($m !== '' && $m !== 'autre') {
                $machines[$m] = trim((string) $x['modele']) ?: ($noms[$m] ?? $m);
            }
        }
    }
    $distri = [];
    $prio = null;
    if ($c && trim((string) ($c['marques_distribuees'] ?? '')) !== '') {
        $distri = ma_csv($c['marques_distribuees']);
        $prio = $c['marque_prioritaire'] ?: (count($distri) === 1 ? $distri[0] : null);
    } else {
        [$distri] = ma_client_liste_distributeurs($db, $c ?: ['compte_distributeur' => $d['compte_distributeur'] ?? null, 'email' => $email, 'tel' => $tel]);
        $prio = count($distri) === 1 ? $distri[0] : null;
    }
    $parMachine = count($machines) === 1 ? [array_key_first($machines), 'sa machine connue : ' . reset($machines)] : null;
    $parDistri = $prio ? [$prio, count($distri) > 1 ? 'marque prioritaire du distributeur' : 'le distributeur ne vend que cette marque'] : null;
    foreach ($service === 'sav' ? [$parMachine, $parDistri] : [$parDistri, $parMachine] as $x) {
        if ($x) {
            return $x;
        }
    }
    // 3. Le nom de la société, s'il porte le nom complet d'une marque.
    $soc = ma_plat((string) ($d['societe'] ?? ''));
    foreach ($marques as $x) {
        foreach (array_filter(preg_split('/[^a-z0-9]+/', ma_plat((string) $x['libelle']) . ' ' . ma_plat((string) $x['code'])) ?: [], fn($w) => strlen($w) >= 4) as $w) {
            if ($soc !== '' && ma_mot_present($soc, $w)) {
                return [ma_plat($x['code']), 'nom de la société'];
            }
        }
    }
    return ['', ''];
}

function ma_rep_router(PDO $db, array $d): array
{
    $params = $db->query('SELECT cle, valeur FROM parametres')->fetchAll(PDO::FETCH_KEY_PAIR);
    $listes = ma_rep_listes($db);
    $service = ma_rep_service($d['service'] ?? null);
    $documentSav = ma_rep_document_sav($d);
    if ($documentSav) {
        $service = 'commercial';
    }
    $marque = ma_rep_marque($d['marque'] ?? null, $d['modele'] ?? null, $listes['marques']);
    $nature = ma_rep_nature($d, $listes['natures']);
    $typeClient = ma_rep_type_client($d);
    // L'urgence (panne, production arrêtée) n'existe qu'au SAV : finance et commerce ne sont jamais urgents.
    $urgent = $service === 'sav' && ma_rep_urgent($d);
    $equip = ma_plat($d['type_equipement'] ?? null);
    $equip = $equip === '' ? '' : (str_contains($equip, 'piston') ? 'piston' : 'autre');
    $dep = ma_departement($d['code_postal'] ?? null, $d['departement'] ?? null);
    $notes = [];
    // Marque non dite : la déduire (texte, client, société) plutôt que d'envoyer la demande par défaut.
    if ($marque === '' || ($marque === 'autre' && ma_rep_marque_inconnue($d['marque'] ?? null))) {
        [$deduite, $pourquoi] = ma_rep_marque_deduite($db, $d, $service, $listes['marques']);
        if ($deduite !== '') {
            $marque = $deduite;
            $notes[] = 'Marque non précisée : ' . (array_column($listes['marques'], 'libelle', 'code')[$deduite] ?? $deduite) . ' déduite (' . $pourquoi . ')';
        } elseif ($marque === 'autre') {
            $marque = '';
        }
    }
    if ($documentSav) {
        $nature = 'schema_electrique';
        $notes[] = 'Schéma ou notice demandé au SAV : envoyé comme une demande commerciale (Devis acquisitions)';
    }

    $contacts = $db->query('SELECT * FROM rep_contacts WHERE actif = 1 ORDER BY nom')->fetchAll();
    $regles = $db->query('SELECT * FROM rep_regles WHERE actif = 1 ORDER BY ordre, id')->fetchAll();

    $critere = compact('service', 'marque', 'nature', 'urgent', 'equip') + ['type_client' => $typeClient];
    $correspond = fn(array $r): bool => ma_rep_regle_correspond($r, $critere);
    // Marques gérées : elles filtrent l'envoi pour un RSO ou un CTA (secteur et marque) ; pour les autres, c'est une information.
    $pourLaMarque = fn(array $c) => !in_array(ma_plat($c['role']), ['rso', 'cta'], true) || !ma_csv($c['marques']) || $marque === ''
        || in_array($marque, ma_csv($c['marques']), true);
    $duRole = fn(string $role) => array_values(array_filter($contacts,
        fn($c) => ma_plat($c['role']) === ma_plat($role) && $pourLaMarque($c)));

    $regle = null;
    foreach ($regles as $r) {
        if ($correspond($r)) {
            $regle = $r;
            break;
        }
    }

    $personnes = [];
    if ($regle) {
        $role = (string) ($regle['cible_role'] ?? '');
        if ($regle['cible'] === 'contacts') {
            $ids = array_map('intval', ma_csv($regle['cible_contacts']));
            $personnes = array_values(array_filter($contacts, fn($c) => in_array((int) $c['id'], $ids, true)));
        } elseif ($regle['cible'] === 'role_departement') {
            $personnes = $dep === null ? [] : array_values(array_filter($duRole($role),
                fn($c) => in_array(strtolower($dep), array_map(fn($x) => str_pad($x, 2, '0', STR_PAD_LEFT), ma_csv($c['departements'])), true)));
            if (!$personnes) {
                $repli = (string) ($regle['repli_role'] ?? '');
                $noms = ['rso' => 'RSO', 'cta' => 'CTA', 'backoffice' => 'back-office support', 'finance' => 'finance'];
                $notes[] = $dep === null
                    ? 'Département du site inconnu : impossible de choisir le ' . ($noms[$role] ?? $role) . ' du secteur'
                    : 'Aucun ' . ($noms[$role] ?? $role) . ' ne couvre le ' . $dep;
                if ($repli !== '') {
                    $personnes = $duRole($repli);
                    $notes[] = 'Relais : ' . ($noms[$repli] ?? $repli);
                }
            }
        } else {
            $personnes = $duRole($role);
        }
    } else {
        $notes[] = 'Aucune règle ne correspond';
    }
    // Candidature, recrutement : ce n'est ni un client ni un prospect, elle part au responsable RH.
    $rh = null;
    if ($service === 'rh' || ($service === 'autre' && ma_est_rh($d))) {
        $rh = ma_responsables($db)['rh'] ?? null;
        if ($rh && (int) $rh['actif'] === 1 && ma_liste_emails($rh['email'] ?? null)) {
            $personnes = [$rh];
            $notes[] = 'Sujet RH (candidature, recrutement) : transmise au responsable RH (' . $rh['nom'] . ')';
        } else {
            $rh = null;
            $notes[] = 'Sujet RH, mais aucun responsable RH n\'est choisi dans « Équipe et accès »';
        }
    }

    // Personne de joignable : le responsable du service, puis le responsable des sujets indéterminés.
    $joignable = fn(array $liste) => array_filter($liste, fn($p) => ma_liste_emails($p['email'] ?? null));
    if (!$joignable($personnes)) {
        $resp = ma_responsables($db);
        foreach ([$service, 'autre'] as $svcResp) {
            $r = $resp[$svcResp] ?? null;
            if ($r && (int) $r['actif'] === 1 && ma_liste_emails($r['email'] ?? null)) {
                $personnes = [$r];
                $notes[] = 'Transmise au responsable ' . (['sav' => 'SAV', 'finance' => 'finance', 'commercial' => 'commerce'][$svcResp] ?? 'des sujets indéterminés')
                    . ' (' . $r['nom'] . ')';
                break;
            }
        }
    }

    $to = [];
    $sms = [];
    foreach ($personnes as $p) {
        $to += ma_liste_emails($p['email'] ?? null);
        if (trim((string) ($p['email'] ?? '')) === '') {
            $notes[] = $p['nom'] . ' : email manquant dans l\'annuaire';
        }
        if ($m = ma_mobile_sms($p['mobile'] ?? null)) {
            $sms[$m] = $m;
        }
    }
    if (!$to) {
        $to = ma_liste_emails($params['rep_repli_email'] ?? 'cyril.mortier@airwco.com');
        $notes[] = 'Aucun destinataire joignable : envoi à l\'adresse de repli';
    }
    $cc = ma_liste_emails($regle['cc'] ?? null) + ($urgent ? ma_liste_emails($params['rep_cc_urgence'] ?? null) : []);
    foreach ($to as $k => $_) {
        unset($cc[$k]);
    }

    $libelle = function (array $liste, string $code): string {
        foreach ($liste as $x) {
            if (ma_plat($x['code']) === $code) {
                return (string) ($x['libelle'] ?? $code);
            }
        }
        return $code === 'autre' ? 'Autre marque' : '';
    };
    $contenu = ma_rep_message($d, [
        'marque_libelle' => $libelle($listes['marques'], $marque), 'nature_libelle' => $nature ? $libelle($listes['natures'], $nature) : '',
        'service' => $service, 'marque' => $marque, 'type_client' => $typeClient, 'urgent' => $urgent,
        'departement' => $dep, 'personnes' => $personnes, 'url' => $params['url_tableau_de_bord']
            ?? 'https://multiairfrance.store/calculateurs/interne/MULTIAIR/',
        'lien_interne' => !empty($d['jeton_interne']) ? ma_url_base($db) . 'demande.php?t=' . $d['jeton_interne'] : '',
    ]);

    return [
        'service' => $service, 'marque' => $marque, 'nature' => $nature, 'type_client' => $typeClient, 'urgent' => $urgent,
        'type_equipement' => $equip, 'departement' => $dep,
        'regle_id' => $regle ? (int) $regle['id'] : null,
        'regle_libelle' => $rh ? 'Ressources humaines' : ($regle['libelle'] ?? 'Aucune règle (repli)'),
        'personnes' => array_map(fn($p) => ['id' => (int) $p['id'], 'nom' => $p['nom'], 'role' => $p['role'],
            'email' => $p['email'], 'mobile' => $p['mobile'], 'membres' => $p['membres'] ?? null], $personnes),
        'to' => implode(';', array_values($to)),
        'cc' => implode(';', array_values($cc)),
        'sms' => implode(';', array_values($sms)),
        'notes' => $notes,
    ] + $contenu;
}

/** Objet, corps HTML et texte SMS de la transmission. L'urgence se voit dès l'objet. */
function ma_rep_message(array $d, array $x): array
{
    $svc = ['sav' => 'SAV', 'commercial' => 'Commercial', 'finance' => 'Finance', 'rh' => 'RH — candidature'][$x['service']] ?? 'Sujet à orienter';
    $marque = (string) ($x['marque_libelle'] ?? '');
    $societe = trim((string) ($d['societe'] ?? $d['distributeur'] ?? '')) ?: 'Société non précisée';
    $contact = trim((string) ($d['contact'] ?? ''));
    $telBrut = ma_tel($d['tel'] ?? $d['telephone'] ?? null);
    $tel = $telBrut && preg_match('/^33(\d{9})$/', $telBrut, $mm) ? '0' . $mm[1] : ($telBrut ?? '');
    $telLisible = preg_match('/^0\d{9}$/', $tel) ? trim(chunk_split($tel, 2, ' ')) : $tel;
    $client = $x['type_client'] === 'distributeur' ? 'Distributeur' : 'Client direct';
    $dep = $x['departement'] ? ' (' . $x['departement'] . ')' : '';

    $nature = (string) ($x['nature_libelle'] ?? '');
    $objet = ($x['urgent'] ? '🔴 URGENT — PRODUCTION ARRÊTÉE — ' : '')
        . $svc . ($marque ? ' ' . $marque : '') . ($nature && $x['service'] === 'commercial' ? ' — ' . $nature : '')
        . ' — ' . $societe . $dep . ' — ' . $client;

    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $qui = implode(', ', array_map(fn($p) => $p['nom'], $x['personnes']));
    $canal = ma_canal($d);
    $sujet = trim((string) ($d['type_panne'] ?? '')) ?: (trim((string) ($d['besoin_commercial'] ?? '')) ?: ($nature ?: (
        trim((string) ($d['reference_facture'] ?? '')) !== '' ? 'Facture ' . trim((string) $d['reference_facture']) : '')));
    $titre = 'Rappeler ' . ($contact ?: 'le client') . ($societe !== 'Société non précisée' ? ' (' . $societe . ')' : '')
        . ($sujet !== '' ? ' — ' . $sujet : '');
    $materiel = trim(implode(' ', array_filter([$marque, trim((string) ($d['modele'] ?? ''))])))
        . (trim((string) ($d['numero_serie'] ?? '')) !== '' ? ' · n° de série ' . trim((string) $d['numero_serie']) : '');
    $site = trim((string) ($d['code_postal'] ?? '')) ?: ($x['departement'] ?? '');
    $lien = (string) ($x['lien_interne'] ?? '');
    $html = ma_mail_gabarit([
        'surtitre' => $x['surtitre'] ?? (!empty($x['transfert']) ? 'Demande transférée' : 'Nouvelle demande ' . $svc),
        'bandeau' => $x['urgent'] ? 'URGENT — production arrêtée · à rappeler tout de suite' : '',
        'etiquettes' => [
            $x['urgent'] ? ['URGENT', '#b3261e', '#ffffff'] : ['À rappeler', '#fff1e0', '#9a4a06'],
            ['Reçue ' . (MA_CANAUX[$canal][1] ?? 'par téléphone'), '#eef1f4', '#334155'],
        ],
        'titre' => $titre,
        'corps' => !empty($x['transfert']) ? '<p style="margin:0;background:#e5edfb;color:#1d4ed8;border-radius:10px;padding:10px 14px;font-weight:600">'
            . $e($x['transfert']) . '</p>' : '',
        'fiche' => ma_mail_fiche([
            ['Téléphone', $telLisible ? '<a href="tel:+' . $e($telBrut) . '" style="color:#0f2f52;font-weight:800;font-size:16px;text-decoration:none">' . $e($telLisible) . '</a>' : '', true],
            ['Client', $societe . ' · ' . mb_strtolower($client), false],
            ['Site', $site, false],
            ['Matériel', $materiel, false],
            ['Équipement', $d['type_equipement'] ?? '', false],
            ['Demande', $sujet !== ($d['type_panne'] ?? null) ? $sujet : '', false],
            ['Problème', $d['type_panne'] ?? $d['description'] ?? '', false],
            ['Pourquoi urgent', $x['urgent'] ? ($d['justification_urgence'] ?? '') : '', false],
            ['Résumé', $d['resume'] ?? '', false],
            ['E-mail du client', $d['email'] ?? '', false],
            ['Transmise à', $qui, false],
        ]),
        'bouton' => $lien !== '' ? ['Ouvrir la demande — je la prends en charge', $lien] : ['Ouvrir la plateforme Multiair', $x['url']],
        'apres' => 'Le client a reçu un message de confirmation. Il est prévenu automatiquement quand vous prenez la demande, '
            . 'planifiez un rappel ou la marquez traitée.<br>Répondre à cet e-mail écrit directement au client.',
        'pied' => 'Plateforme Multiair — le lien de ce message est réservé à l\'équipe.',
    ]);

    $sms = ($x['urgent'] ? 'URGENT prod arretee - ' : '') . 'Multiair ' . $svc . ($marque ? ' ' . $marque : '')
        . ' : ' . $societe . $dep . ' - rappeler ' . ($contact ?: 'le client') . ($telLisible ? ' au ' . $telLisible : '')
        . (trim((string) ($d['type_panne'] ?? $d['resume'] ?? '')) !== '' ? ' - ' . trim((string) ($d['type_panne'] ?? $d['resume'])) : '');
    $lienSms = (string) ($x['lien_interne'] ?? '');
    $max = $lienSms !== '' ? 300 - mb_strlen($lienSms) - 3 : 300;
    if (mb_strlen($sms) > $max) {
        $sms = mb_substr($sms, 0, $max - 3) . '...';
    }
    if ($lienSms !== '') {
        $sms .= ' - ' . $lienSms;
    }
    return ['objet' => $objet, 'mail_html' => $html, 'sms_texte' => $sms];
}

// ------------------------------------------------------------------------ Répondeur : tableaux de routage
//
// L'écran ne montre pas de règles : il montre, pour chaque service, un tableau « qui reçoit
// quoi ». SAV : marque × type de client. Commerce : nature de la demande × marque. Finance :
// toutes les personnes de la finance. Les règles sont reconstruites à partir de ces tableaux.

/** Lignes et colonnes des tableaux. */
function ma_rep_grille_axes(): array
{
    return [
        'sav_marques' => ['worthington', 'mauguiere', 'pneumatech', 'abac', 'autre'],
        'sav_clients' => ['direct', 'distributeur'],
        'sav_choix' => ['rso', 'cta', 'backoffice', 'repli'],
        'com_natures' => ['commande_pieces', 'devis_pieces', 'commande_equipement', 'devis_equipement'],
        'com_marques' => ['abac', 'worthington', 'mauguiere', 'pneumatech', 'autre'],
    ];
}

/** Les tableaux tels que les règles actuelles les appliquent. */
function ma_rep_grilles_lire(PDO $db): array
{
    $axes = ma_rep_grille_axes();
    $regles = $db->query('SELECT * FROM rep_regles WHERE actif = 1 ORDER BY ordre, id')->fetchAll();
    $premiere = function (array $critere, ?callable $garder = null) use ($regles): ?array {
        foreach ($regles as $r) {
            if (($garder === null || $garder($r)) && ma_rep_regle_correspond($r, $critere)) {
                return $r;
            }
        }
        return null;
    };
    $sav = [];
    foreach ($axes['sav_marques'] as $m) {
        foreach ($axes['sav_clients'] as $t) {
            $r = $premiere(['service' => 'sav', 'marque' => $m, 'type_client' => $t]);
            $sav[$m][$t] = $r && in_array($r['cible_role'], ['rso', 'cta', 'backoffice'], true) ? $r['cible_role'] : 'repli';
        }
    }
    $idDe = fn(?array $r) => $r && $r['cible'] === 'contacts' ? (int) (ma_csv($r['cible_contacts'])[0] ?? 0) ?: null : null;
    // Une case du commerce ne lit que les règles qui précisent une nature : l'acquisition et
    // « tout le reste » ont leurs propres lignes.
    $commerce = [];
    foreach ($axes['com_natures'] as $n) {
        foreach ($axes['com_marques'] as $m) {
            $commerce[$n][$m] = $idDe($premiere(['service' => 'commercial', 'marque' => $m, 'nature' => $n],
                fn($r) => trim((string) $r['natures']) !== ''));
        }
    }
    $acq = $premiere(['service' => 'commercial', 'marque' => 'ovity', 'nature' => 'autre'],
        fn($r) => trim((string) $r['natures']) === '' && trim((string) $r['marques']) !== '');
    $reste = $premiere(['service' => 'commercial', 'marque' => 'autre', 'nature' => 'autre'],
        fn($r) => trim((string) $r['natures']) === '' && trim((string) $r['marques']) === '');
    $schemas = $premiere(['service' => 'commercial', 'marque' => 'autre', 'nature' => 'schema_electrique'],
        fn($r) => ma_csv($r['natures']) === ['schema_electrique'] && trim((string) $r['marques']) === '');
    return ['sav' => $sav, 'commerce' => $commerce, 'acquisitions' => $idDe($acq), 'schemas' => $idDe($schemas), 'reste' => $idDe($reste)];
}

/** Reconstruit les règles à partir des tableaux. Une case vide renvoie à l'adresse de repli. */
function ma_rep_grilles_enregistrer(PDO $db, array $g): void
{
    $axes = ma_rep_grille_axes();
    $noms = ['worthington' => 'Worthington', 'mauguiere' => 'Mauguière', 'pneumatech' => 'Pneumatech', 'abac' => 'ABAC', 'autre' => 'autre marque'];
    $cibles = ['rso' => 'RSO du secteur', 'cta' => 'CTA du secteur', 'backoffice' => 'back-office'];
    $natures = ['commande_pieces' => 'Pièces : commande / livraison', 'devis_pieces' => 'Devis pièces / SAV',
        'commande_equipement' => 'Équipement : commande / livraison', 'devis_equipement' => 'Devis équipement'];
    $contacts = $db->query('SELECT id, nom FROM rep_contacts')->fetchAll(PDO::FETCH_KEY_PAIR);
    $ins = $db->prepare('INSERT INTO rep_regles(ordre, libelle, service, marques, type_client, natures, cible, cible_role, cible_contacts, repli_role, actif)
        VALUES (?,?,?,?,?,?,?,?,?,?,1)');
    $db->beginTransaction();
    $db->exec("DELETE FROM rep_regles WHERE service IN ('finance', 'sav', 'commercial')");
    $ins->execute([10, 'Finance → toutes les personnes de la finance', 'finance', null, null, null, 'role', 'finance', null, null]);
    $ordre = 20;
    foreach ($axes['sav_marques'] as $m) {
        foreach ($axes['sav_clients'] as $t) {
            $v = (string) ($g['sav'][$m][$t] ?? 'repli');
            if (!isset($cibles[$v])) {
                continue;
            }
            $ins->execute([$ordre++, 'SAV ' . $noms[$m] . ' — ' . ($t === 'direct' ? 'client direct' : 'distributeur') . ' → ' . $cibles[$v],
                'sav', $m, $t, null, $v === 'backoffice' ? 'role' : 'role_departement', $v, null, $v === 'backoffice' ? null : 'backoffice']);
        }
    }
    $boite = fn($id) => ($id && isset($contacts[(int) $id])) ? (int) $id : null;
    if ($id = $boite($g['acquisitions'] ?? null)) {
        $ins->execute([95, 'Acquisitions OVITY / FITEC → ' . $contacts[$id], 'commercial', 'ovity,fitec', null, null, 'contacts', null, (string) $id, null]);
    }
    if ($id = $boite($g['schemas'] ?? null)) {
        $ins->execute([96, 'Schéma électrique, notices (toutes marques) → ' . $contacts[$id], 'commercial', null, null, 'schema_electrique', 'contacts', null, (string) $id, null]);
    }
    $ordre = 100;
    foreach ($axes['com_natures'] as $n) {
        foreach ($axes['com_marques'] as $m) {
            if ($id = $boite($g['commerce'][$n][$m] ?? null)) {
                $ins->execute([$ordre, $natures[$n] . ' — ' . $noms[$m] . ' → ' . $contacts[$id], 'commercial', $m, null, $n, 'contacts', null, (string) $id, null]);
            }
            $ordre++;
        }
    }
    if ($id = $boite($g['reste'] ?? null)) {
        $ins->execute([190, 'Commercial — tout le reste → ' . $contacts[$id], 'commercial', null, null, null, 'contacts', null, (string) $id, null]);
    }
    $db->commit();
}

/** Annuaire et tableaux de départ, d'après les schémas SAV / finance / commerce fournis par Multiair. */
function ma_rep_routage_initial(PDO $db): void
{
    $c = $db->prepare('INSERT INTO rep_contacts(nom, role, email, membres, competences, externe, actif, commentaire) VALUES (?,?,?,?,?,?,1,?)');
    $ajout = function (string $nom, string $role, ?string $email, string $membres = '', string $activite = '', ?string $commentaire = null) use ($db, $c): int {
        $c->execute([$nom, $role, $email, $membres ?: null, $activite ?: null, $role === 'cta' ? 1 : 0, $commentaire]);
        return (int) $db->lastInsertId();
    };
    // Finance
    $ajout('Compta clients', 'finance', 'Compta.clients@airwco.com', '', 'Facturation, règlements', 'Boîte partagée de la finance');
    // SAV
    $ajout('Julien', 'backoffice', null, '', 'Support technique distributeurs', 'Email et portable à compléter');
    $ajout('Marien', 'backoffice', null, '', 'Support technique distributeurs', 'Email et portable à compléter');
    // Commerce : les boîtes partagées et ceux qui les lisent
    $b = [];
    $b['cts_abac'] = $ajout('CTS commandes ABAC', 'boite', 'commandes.abac.pieces@multiairfrance.fr',
        'Aurelien Slastan, Prisca Vieille, Audrey Dovillers, Nadiya Messioui, Marie Laure Gomez, Anaelle Alexandre',
        'Commandes et suivi de livraison des pièces ABAC');
    $b['cts_frb'] = $ajout('CTS commandes FRB', 'boite', 'commandes.pieces@multiairfrance.fr', 'Stephanie Quesmel',
        'Commandes et suivi de livraison des pièces Worthington, Mauguière, Pneumatech');
    $b['cts_devis'] = $ajout('CTS devis', 'boite', 'devis.pieces@multiairfrance.fr',
        'Melvin Mayennaquiby, Axel Grimaud, Nicolas Boulet, Charline Laptes, Ndeye Beye', 'Devis pièces détachées et SAV, toutes marques');
    $b['pad_cdes'] = $ajout('PAD commandes', 'boite', 'commandes.abac.materiel@multiairfrance.fr',
        'Prisca Vieille, Audrey Dovillers, Nadiya Messioui, Marie Laure Gomez, Anaelle Alexandre, Aurelien Slastan, Doriane Afonso Da Silva',
        'Commandes et suivi de livraison des équipements ABAC');
    $b['pad_devis'] = $ajout('PAD devis', 'boite', 'devis.abac.materiel@multiairfrance.fr',
        'Aurelien Slastan, Prisca Vieille, Audrey Dovillers, Nadiya Messioui, Marie Laure Gomez, Anaelle Alexandre', 'Devis équipements ABAC');
    $b['aim_cdes'] = $ajout('AIM commandes', 'boite', 'commandes.materiel@multiairfrance.fr',
        'Marie Jotterand, Mathieu Patte, Aurelien Slastan, Prisca Vieille, Audrey Dovillers, Nadiya Messioui, Marie Laure Gomez, Anaelle Alexandre, Doriane Afonso Da Silva',
        'Commandes et suivi de livraison des équipements Worthington et Mauguière');
    $b['devis_mat'] = $ajout('Devis matériel neuf', 'boite', 'devis.materiel@multiairfrance.fr', 'Celine Charlier, Chloe Baudet',
        'Devis équipements Worthington, Mauguière, Pneumatech');
    $b['acq'] = $ajout('Devis acquisitions', 'boite', 'devis.acquisitions@multiairfrance.fr', 'Cecile Ollier, Bruno Picciano',
        'Acquisitions OVITY et FITEC');
    $ajout('Devis techniciens', 'boite', 'devis.techniciens@airwco.com', 'Lionel Lebre, Esteban Godefroy', 'À préciser',
        'Rôle à préciser : aucune case du tableau ne l\'utilise encore');
    foreach (['Gwenaelle Pacheco', 'Doriane Afonso Da Silva', 'Emma De Faria'] as $nom) {
        $ajout($nom, 'direct_projet', null, '', 'Direct / Projet', 'Email à compléter ; critère de routage à préciser');
    }

    $wmp = ['direct' => 'rso', 'distributeur' => 'backoffice'];
    $cts = ['abac' => $b['cts_abac'], 'worthington' => $b['cts_frb'], 'mauguiere' => $b['cts_frb'], 'pneumatech' => $b['cts_frb'], 'autre' => null];
    ma_rep_grilles_enregistrer($db, [
        'sav' => ['worthington' => $wmp, 'mauguiere' => $wmp, 'pneumatech' => $wmp,
            'abac' => ['direct' => 'cta', 'distributeur' => 'backoffice'], 'autre' => ['direct' => 'repli', 'distributeur' => 'repli']],
        'commerce' => [
            'commande_pieces' => $cts,
            'devis_pieces' => array_fill_keys(['abac', 'worthington', 'mauguiere', 'pneumatech', 'autre'], $b['cts_devis']),
            // Commande d'équipement Pneumatech : pas de boîte désignée dans le tableau fourni.
            'commande_equipement' => ['abac' => $b['pad_cdes'], 'worthington' => $b['aim_cdes'], 'mauguiere' => $b['aim_cdes'], 'pneumatech' => null, 'autre' => null],
            'devis_equipement' => ['abac' => $b['pad_devis'], 'worthington' => $b['devis_mat'], 'mauguiere' => $b['devis_mat'], 'pneumatech' => $b['devis_mat'], 'autre' => null],
        ],
        'acquisitions' => $b['acq'],
        'reste' => null,
    ]);
}

// ------------------------------------------------------------------ Suivi des demandes du répondeur
// Deux liens secrets par demande : l'un pour l'équipe (voir et faire avancer la demande sans
// compte), l'autre pour le client (voir où en est SA demande, rien d'autre). Aucun des deux ne
// montre le portable ni l'e-mail d'un collaborateur.

function ma_url_base(PDO $db): string
{
    $st = $db->prepare("SELECT valeur FROM parametres WHERE cle = 'url_tableau_de_bord'");
    $st->execute();
    $url = trim((string) ($st->fetchColumn() ?: 'https://multiairfrance.store/calculateurs/interne/MULTIAIR/'));
    $url = preg_replace('/[#?].*$/', '', $url);
    return rtrim(preg_replace('#/index\.php$#', '/', $url), '/') . '/';
}

function ma_param(PDO $db, string $cle, string $defaut = ''): string
{
    $st = $db->prepare('SELECT valeur FROM parametres WHERE cle = ?');
    $st->execute([$cle]);
    $v = $st->fetchColumn();
    return $v === false || $v === null || trim((string) $v) === '' ? $defaut : (string) $v;
}

function ma_jeton(): string
{
    return bin2hex(random_bytes(16));
}

/** Liens de suivi d'une demande (vides si la demande n'a pas encore ses jetons). */
/**
 * Lien d'équipe (demande.php) : valable tant que la demande est ouverte, puis 30 jours après qu'elle est
 * traitée (décision de Cyril, 17/11 ; paramètre lien_interne_jours). Rouverte ou retransférée : il remarche.
 */
function ma_lien_interne_expire(PDO $db, array $dem): bool
{
    if (($dem['statut'] ?? '') !== 'traite') {
        return false;
    }
    $jours = (int) (ma_param($db, 'lien_interne_jours', '30') ?: 30);
    $t = strtotime((string) (($dem['traite_at'] ?? '') ?: ($dem['created_at'] ?? '')));
    return $t !== false && $t < time() - $jours * 86400;
}

function ma_rep_liens(PDO $db, array $dem): array
{
    $base = ma_url_base($db);
    return [
        'interne' => !empty($dem['jeton_interne']) ? $base . 'demande.php?t=' . $dem['jeton_interne'] : '',
        'client' => !empty($dem['jeton_client']) ? $base . 'suivi.php?c=' . $dem['jeton_client'] : '',
    ];
}

function ma_date_fr(?string $dt, bool $heure = true): string
{
    $t = $dt ? strtotime($dt) : false;
    if (!$t) {
        return '';
    }
    $jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    return $jours[(int) date('w', $t)] . ' ' . date('d/m', $t) . ($heure && date('H:i', $t) !== '00:00' ? ' à ' . date('G\hi', $t) : '');
}

function ma_rep_service_libelle(?string $svc): string
{
    return ['SAV' => 'service après-vente', 'COMMERCIAL' => 'service commercial', 'FINANCE' => 'service comptabilité', 'RH' => 'service ressources humaines'][strtoupper((string) $svc)]
        ?? 'service client';
}

/**
 * Personnes qui peuvent prendre la demande en charge : les destinataires, et pour une boîte
 * partagée, les personnes qui la lisent. Sert à la liste « Qui êtes-vous ? » de la page interne.
 */
function ma_rep_personnes_demande(PDO $db, array $dem): array
{
    $noms = [];
    foreach (ma_csv($dem['destinataires'] ?? null) as $nom) {
        $st = $db->prepare('SELECT role, membres FROM rep_contacts WHERE nom = ? LIMIT 1');
        $st->execute([$nom]);
        $c = $st->fetch();
        if ($c && $c['role'] === 'boite' && trim((string) $c['membres']) !== '') {
            foreach (ma_csv($c['membres']) as $m) {
                $noms[$m] = $m;
            }
        } else {
            $noms[$nom] = $nom;
        }
    }
    return array_values($noms);
}

const MA_CANAUX = ['telephone' => ['Téléphone', 'par téléphone'], 'whatsapp' => ['WhatsApp', 'sur WhatsApp'],
    'chat' => ['Chat du site', 'par le chat du site'], 'email' => ['E-mail', 'par e-mail']];

/** Canal d'une demande : celui qui est indiqué, sinon déduit de sa source. */
function ma_canal(array $d): string
{
    $c = ma_plat($d['canal'] ?? null);
    if (isset(MA_CANAUX[$c])) {
        return $c;
    }
    $src = ma_plat($d['source'] ?? null);
    return str_contains($src, 'chat') ? 'chat' : (in_array($src, ['email', 'adv', 'mail'], true) ? 'email' : ($src === 'whatsapp' ? 'whatsapp' : 'telephone'));
}

/**
 * Objet de la demande tel que le client le reconnaît : matériel et problème, sans jargon interne.
 * Court (une ligne, 120 caractères au plus) ; pour un e-mail, son objet plutôt que le début du texte
 * (« Bonjour, … »). $court = false : le texte entier (citation dans une réponse au client).
 */
function ma_rep_objet_client(array $dem, bool $court = true): array
{
    $materiel = trim(($dem['marque'] ?? '') . ' ' . ($dem['modele'] ?? ''));
    $materiel = in_array(ma_plat($materiel), ['inconnue', 'autre'], true) ? '' : $materiel;
    $sujet = trim((string) ($dem['type_panne'] ?: $dem['besoin_commercial'] ?: ($dem['reference_facture'] ? 'Facture ' . $dem['reference_facture'] : '')));
    if (!$court) {
        return [$materiel, $sujet];
    }
    if (preg_match('/E-mail « (.+?) »/u', (string) ($dem['resume'] ?? ''), $m)) {
        $objet = trim(preg_replace('/^\s*((re|tr|fwd?|aw)\s*:\s*)+/iu', '', $m[1]));
        if (mb_strlen($objet) >= 4 && ma_plat($objet) !== 'sans objet') {
            $sujet = $objet;
        }
    }
    return [$materiel, ma_texte_court($sujet)];
}

/** Une ligne courte : sans liens de signature ni retours à la ligne, coupée sur un mot vers $n caractères. */
function ma_texte_court(string $t, int $n = 120): string
{
    $t = preg_replace('/<\s*(?:https?:\/\/|mailto:)[^>]*>|\[\s*(?:https?:\/\/|mailto:)[^\]]*\]/i', '', $t);
    $t = trim(preg_replace('/\s+/u', ' ', $t));
    if (mb_strlen($t) <= $n) {
        return $t;
    }
    $c = mb_substr($t, 0, $n);
    $i = mb_strrpos($c, ' ');
    return rtrim($i !== false && $i > $n - 30 ? mb_substr($c, 0, $i) : $c, ' ,;:.—-') . '…';
}

/** Ce que le client lit à chaque étape : titre, phrase, étape atteinte (1 reçue, 2 prise en charge, 3 traitée). */
function ma_rep_message_client(PDO $db, array $dem, string $evenement): array
{
    $qui = trim((string) ($dem['pris_par'] ?? ''));
    $role = strtoupper((string) $dem['service']) === 'SAV' ? 'responsable technique Multiair' : 'de l\'équipe Multiair';
    $rappel = ma_date_fr($dem['rappel_prevu'] ?? null);
    $num = 'n° ' . $dem['id'];
    switch ($evenement) {
        case 'recue':
            return ['Demande ' . $num . ' enregistrée', 'Votre demande est bien enregistrée et transmise à notre ' . ma_rep_service_libelle($dem['service']) . '.'
                . (($dem['priorite'] ?? '') === 'URGENT' ? ' Elle est traitée en priorité.' : ' Nous vous recontactons au plus vite.'), 1];
        case 'prise_en_charge':
            return ['Demande prise en charge', ($qui !== '' ? $qui . ', ' . $role . ',' : 'Notre équipe') . ' s\'occupe de votre demande ' . $num
                . ($rappel !== '' ? ' et vous rappelle ' . $rappel : ' et va vous recontacter') . '.', 2];
        case 'rappel':
            return ['Rappel prévu ' . $rappel, 'Un rappel est prévu ' . $rappel . ' pour votre demande ' . $num
                . ($qui !== '' ? ', par ' . $qui . ', ' . $role : '') . '.', 2];
        case 'traitee':
            return ['Demande traitée', 'Votre demande ' . $num . ' est traitée. Merci de votre confiance.', 3];
        case 'relance_client':
            $futur = !empty($dem['rappel_prevu']) && strtotime((string) $dem['rappel_prevu']) > time();
            return ['Demande toujours en cours', 'Votre demande ' . $num . ' est toujours en cours' . ($qui !== '' ? ', suivie par ' . $qui . ', ' . $role : '') . '. '
                . ($futur ? 'Votre rappel reste prévu ' . ma_date_parlee($dem['rappel_prevu']) . ', et nous avons prévenu l\'équipe de votre appel.'
                    : 'Nous avons relancé l\'équipe pour qu\'elle vous recontacte au plus vite.'), 2];
        case 'rouverte':
            return ['Demande rouverte', 'Votre demande ' . $num . ' a été rouverte et transmise à nouveau à notre équipe. Nous vous recontactons au plus vite.', 1];
        case 'annulee':
            return ['Demande annulée', 'Votre demande ' . $num . ' est annulée, comme vous l\'avez demandé. Merci de nous avoir prévenus.', 3];
    }
    return ['', '', 1];
}

/** Texte envoyé au client par WhatsApp. Jamais de coordonnée interne. */
function ma_rep_texte_client(PDO $db, array $dem, string $evenement): string
{
    [$titre, $phrase, $etape] = ma_rep_message_client($db, $dem, $evenement);
    if ($titre === '') {
        return '';
    }
    $bonjour = ma_rep_bonjour($db, $dem);
    $fin = $etape < 3 ? "\nSuivre ma demande : " . ma_rep_liens($db, $dem)['client']
        : "\nUne question ? Standard Multiair : " . ma_param($db, 'rep_standard_tel', '01 34 32 95 00');
    return '*' . $titre . "*\n" . $bonjour . "\n" . $phrase . $fin;
}

/** Version e-mail du même message : gabarit Multiair, barre d'avancement, bouton de suivi. */
function ma_rep_html_client(PDO $db, array $dem, string $evenement): string
{
    [$titre, $phrase, $etape] = ma_rep_message_client($db, $dem, $evenement);
    [$materiel, $sujet] = ma_rep_objet_client($dem);
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $standard = ma_param($db, 'rep_standard_tel', '01 34 32 95 00');
    $bonjour = ma_rep_bonjour($db, $dem);
    return ma_mail_gabarit([
        'titre' => $titre,
        'corps' => '<p style="margin:0 0 10px">' . $e($bonjour) . '</p><p style="margin:0">' . $e($phrase) . '</p>',
        'avancement' => ma_mail_avancement($etape),
        'fiche' => ma_mail_fiche([['Demande', 'n° ' . $dem['id'], false], ['Matériel', $materiel, false], ['Objet', $sujet, false]]),
        'bouton' => ['Suivre ma demande', ma_rep_liens($db, $dem)['client']],
        'apres' => ($etape < 3 ? 'Un complément, une photo ? <b>Répondez simplement à cet e-mail</b> : il est ajouté à votre demande et transmis à la personne qui la suit.<br>' : '')
            . 'Une question ? Appelez notre standard au <b>' . $e($standard) . '</b> en indiquant le n° ' . (int) $dem['id'] . '.',
        'pied' => 'Multiair France · Vous recevez ce message car vous avez contacté notre service.',
    ]);
}

/**
 * Prévient le client d'une étape (reçue, prise en charge, rappel prévu, traitée). Le texte est
 * préparé ici ; l'envoi (WhatsApp, e-mail) est fait par le scénario Make dont l'adresse est dans
 * le paramètre rep_webhook_suivi. Sans ce paramètre, rien ne part : la plateforme reste la référence.
 */
function ma_rep_notifier_client(PDO $db, array $dem, string $evenement): array
{
    $tel = (string) ($dem['tel'] ?? '');
    [$titre] = ma_rep_message_client($db, $dem, $evenement);
    // Pas d'e-mail à une adresse système, ni plus de 3 accusés en une heure à la même adresse :
    // un accusé qui rebondit ne doit jamais relancer une boucle.
    $email = str_contains((string) ($dem['email'] ?? ''), '@') ? trim((string) $dem['email']) : '';
    $bloque = '';
    if ($email !== '' && ma_email_sans_reponse($email)) {
        $bloque = 'adresse système';
    } elseif ($email !== '' && in_array($evenement, ['recue', 'relance_client', 'rouverte'], true)) {
        $q = $db->prepare("SELECT COUNT(*) FROM rep_evenements e JOIN rep_demandes d ON d.id = e.demande_id
            WHERE e.type = 'client_prevenu' AND lower(d.email) = lower(?) AND e.date >= ? AND e.detail LIKE ?");
        $q->execute([$email, date('Y-m-d H:i:s', time() - 3600), '%"canal":"E-mail"%']);
        if ((int) $q->fetchColumn() >= 3) {
            $bloque = 'déjà 3 e-mails à cette adresse en une heure';
        }
    }
    if ($bloque !== '') {
        $email = '';
    }
    $payload = [
        'evenement' => $evenement,
        'demande_id' => (int) $dem['id'],
        'service' => $dem['service'] ?? '',
        'contact' => $dem['contact'] ?? '',
        'societe' => $dem['societe'] ?? '',
        'tel' => $tel,
        // WhatsApp n'autorise pas d'écrire en premier à quelqu'un venu par le chat du site ou par e-mail.
        'mobile' => (bool) preg_match('/^33[67]\d{8}$/', $tel) && in_array(ma_canal($dem), ['telephone', 'whatsapp'], true),
        'email' => $email,
        'lien' => ma_rep_liens($db, $dem)['client'],
        // Sans guillemets doubles ni antislash : le texte est inséré tel quel dans le JSON WhatsApp de Make.
        'texte' => str_replace(['"', '\\'], ["'", '/'], ma_rep_texte_client($db, $dem, $evenement)),
        'objet' => 'Multiair — ' . $titre,
        'html' => ma_rep_html_client($db, $dem, $evenement),
    ];
    $statut = ma_webhook_suivi($db, $payload);
    $db->prepare('INSERT INTO executions_log(scenario, date, statut, type_evenement, resume, payload) VALUES (?,?,?,?,?,?)')
        ->execute(['repondeur', ma_now(), str_starts_with($statut, 'échec') ? 'erreur' : 'info', 'suivi_client_' . $evenement,
            'Demande ' . $dem['id'] . ' — client prévenu : ' . $statut, json_encode(['texte' => $payload['texte']], JSON_UNESCAPED_UNICODE)]);
    $canaux = [];
    if ($payload['mobile']) {
        $canaux[] = ['canal' => 'WhatsApp', 'a' => ma_tel_lisible($tel)];
    }
    if ($payload['email'] !== '') {
        $canaux[] = ['canal' => 'E-mail', 'a' => $payload['email']];
    }
    ma_rep_evenement($db, (int) $dem['id'], 'client_prevenu', 'Plateforme', 'make',
        'Client prévenu — ' . $titre . ($canaux ? ' (' . implode(' + ', array_column($canaux, 'canal')) . ')' : ($bloque !== '' ? '' : ' — aucun WhatsApp ni e-mail connu'))
            . ($bloque !== '' ? ' — e-mail non envoyé : ' . $bloque : ''),
        ['etape' => $evenement, 'canaux' => $canaux, 'texte' => $payload['texte'], 'envoi' => $statut] + ($bloque !== '' ? ['email_bloque' => $bloque] : []));
    return $payload + ['envoi' => $statut];
}

/** Vrai si l'équipe a déjà écrit au client depuis la plateforme pour cette demande. */
function ma_rep_a_reponse(PDO $db, int $id): bool
{
    $q = $db->prepare("SELECT 1 FROM rep_evenements WHERE demande_id = ? AND type = 'reponse' LIMIT 1");
    $q->execute([$id]);
    return (bool) $q->fetchColumn();
}

/**
 * Images collées dans une réponse au client (captures d'écran…) : vraie image PNG, JPEG, GIF ou WebP,
 * 8 Mo au plus chacune, 20 Mo et 10 images au plus en tout. Rend [n, nom, contenu, largeur].
 */
function ma_rep_images_reponse(array $images): array
{
    $images = array_values(array_filter($images, 'is_array'));
    if (count($images) > 10) {
        throw new InvalidArgumentException('10 images au plus par réponse');
    }
    $out = [];
    $total = 0;
    foreach ($images as $i => $im) {
        $n = max(1, (int) ($im['n'] ?? $i + 1));
        $brut = base64_decode(preg_replace('/^data:[^,]*,/', '', (string) ($im['data'] ?? '')), true);
        if ($brut === false || $brut === '') {
            throw new InvalidArgumentException('Image ' . $n . ' illisible : collez-la à nouveau');
        }
        if (strlen($brut) > 8 * 1048576) {
            throw new InvalidArgumentException('Image ' . $n . ' trop lourde (8 Mo au plus)');
        }
        $total += strlen($brut);
        $info = @getimagesizefromstring($brut);
        $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'][$info['mime'] ?? ''] ?? null;
        if (!$ext) {
            throw new InvalidArgumentException('Image ' . $n . ' : format non reconnu (PNG, JPEG, GIF ou WebP)');
        }
        $base = trim((string) ($im['nom'] ?? ''));
        $nom = $base !== '' ? pathinfo(ma_piece_nom($base), PATHINFO_FILENAME) : '';
        $out[] = ['n' => $n, 'nom' => ($nom !== '' ? $nom : 'image-' . $n) . '.' . $ext, 'contenu' => $brut, 'largeur' => (int) ($info[0] ?? 0)];
    }
    if ($total > 20 * 1048576) {
        throw new InvalidArgumentException('Images trop lourdes au total (20 Mo au plus) : envoyez-en moins à la fois');
    }
    return $out;
}

/**
 * Fichiers à envoyer au client avec une réponse : pièces de la demande (ajoutées par l'équipe, reçues du
 * client…), de tout type (PDF, ZIP, Word, Excel, plans…). Chacune doit être enregistrée sur cette demande.
 */
function ma_rep_pieces_pour_client(PDO $db, int $demandeId, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (count($ids) > 20) {
        throw new InvalidArgumentException('20 fichiers au plus par réponse');
    }
    $st = $db->prepare('SELECT * FROM rep_pieces WHERE id = ? AND demande_id = ?');
    $out = [];
    foreach ($ids as $pid) {
        $st->execute([$pid, $demandeId]);
        $p = $st->fetch();
        $st->closeCursor();
        $chemin = $p && !empty($p['fichier']) ? ma_pieces_dossier() . '/' . basename((string) $p['fichier']) : '';
        if (!$p || !empty($p['erreur']) || $chemin === '' || !is_file($chemin)) {
            throw new InvalidArgumentException('Fichier introuvable sur la demande' . ($p ? ' : ' . $p['nom'] : '') . ' — ajoutez-le à nouveau');
        }
        $out[] = ['id' => (int) $p['id'], 'nom' => (string) $p['nom'], 'taille' => (int) filesize($chemin), 'envoye_client_at' => $p['envoye_client_at'] ?? null];
    }
    return $out;
}

/**
 * Réponse écrite au client depuis la plateforme. Elle part de l'adresse générique (compte d'envoi du
 * scénario Make de suivi), avec la personne qui répond en copie, dans le fil de l'e-mail d'origine.
 * L'objet garde « demande n° X » : la réponse du client revient sur la même demande.
 * Fichiers : images (dans le texte) et pièces de la demande de tout type, joints et téléchargeables par lien.
 */
function ma_rep_repondre_client(PDO $db, array $dem, array $user, string $message, array $images = [], array $pieceIds = []): array
{
    $message = trim(str_replace("\r", '', $message));
    $imgs = ma_rep_images_reponse($images);
    $docs = ma_rep_pieces_pour_client($db, (int) $dem['id'], $pieceIds);
    if ($message === '' && !$imgs && !$docs) {
        throw new InvalidArgumentException('Écrivez votre réponse');
    }
    if (mb_strlen($message) > 10000) {
        throw new InvalidArgumentException('Réponse trop longue (10 000 caractères au plus)');
    }
    $client = trim((string) ($dem['email'] ?? ''));
    if (!ma_liste_emails($client)) {
        throw new InvalidArgumentException('Pas d\'adresse e-mail pour ce client : complétez-la ou appelez-le');
    }
    if (ma_email_sans_reponse($client)) {
        throw new InvalidArgumentException('Adresse automatique (' . $client . ') : on ne peut pas lui répondre');
    }
    $id = (int) $dem['id'];
    $now = ma_now();
    // Qui répond : nom, fonction et adresse pour la copie.
    $q = $db->prepare('SELECT nom, email, fonction FROM rep_contacts WHERE id = ?');
    $q->execute([(int) ($user['id'] ?? 0)]);
    $c = $q->fetch() ?: [];
    // Lectures fermées tout de suite : sinon SQLite garde ouvertes les écritures qui suivent pendant l'appel à Make
    // (et Make, qui télécharge aussitôt les fichiers par le lien du client, ne les trouverait pas encore marqués).
    $q->closeCursor();
    $nom = trim((string) ($c['nom'] ?? $user['nom'] ?? '')) ?: 'L\'équipe Multiair';
    $copie = array_values(ma_liste_emails((string) ($c['email'] ?? $user['email'] ?? '')))[0] ?? '';
    // Fil de l'e-mail d'origine, s'il y en a un.
    $a = $db->prepare('SELECT sujet, message_id, date, message FROM adv_demandes WHERE demande_id = ? ORDER BY id LIMIT 1');
    $a->execute([$id]);
    $orig = $a->fetch() ?: [];
    $a->closeCursor();
    $sujet = trim(preg_replace('/^\s*((re|tr|fwd?|aw)\s*:\s*)+/iu', '', (string) ($orig['sujet'] ?? '')));
    $sujet = trim(preg_replace('/\s*[—-]\s*demande\s+n\W{0,2}\s*\d+\s*$/iu', '', $sujet));
    $objet = $sujet !== '' ? 'Re: ' . $sujet . ' — demande n° ' . $id : 'Votre demande n° ' . $id . ' — Multiair France';
    [$materiel, $quoi] = ma_rep_objet_client($dem, false);
    $citation = trim((string) ($orig ? ma_email_corps($orig['message'] ?? '', $orig['sujet'] ?? null) : $quoi));
    if (mb_strlen($citation) > 1500) {
        $citation = mb_substr($citation, 0, 1497) . '…';
    }
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $gris = 'color:#5b6675';
    $standard = ma_param($db, 'rep_standard_tel', '01 34 32 95 00');
    // Images : enregistrées sur la demande, montrées dans l'e-mail par le lien de suivi du client
    // (il ne donne que les images qu'on lui a envoyées), et jointes à l'e-mail par Make.
    $parN = [];
    if (($imgs || $docs) && empty($dem['jeton_client'])) {
        $dem['jeton_client'] = ma_jeton();
        $db->prepare('UPDATE rep_demandes SET jeton_client = ? WHERE id = ?')->execute([$dem['jeton_client'], $id]);
    }
    $lienClient = ($imgs || $docs) ? ma_rep_liens($db, $dem)['client'] : '';
    if ($imgs) {
        foreach ($imgs as $im) {
            $p = ma_piece_ajouter($db, $id, $im['nom'], null, $im['contenu'], 'reponse', $nom, null, null, false);
            if (!empty($p['erreur'])) {
                ma_rep_pieces_retirer($db, array_column($parN, 'id'));
                $db->prepare('DELETE FROM rep_pieces WHERE id = ?')->execute([(int) $p['id']]);
                throw new InvalidArgumentException('Image ' . $im['n'] . ' : ' . $p['erreur']);
            }
            $parN[$im['n']] = ['id' => (int) $p['id'], 'nom' => $p['nom'], 'url' => $lienClient . '&image=' . (int) $p['id'], 'largeur' => $im['largeur']];
        }
    }
    $bloc = fn(array $p) => '<div style="margin:14px 0"><a href="' . $e($p['url']) . '"><img src="' . $e($p['url']) . '" alt="' . $e($p['nom']) . '" width="'
        . min(600, $p['largeur'] ?: 600) . '" style="display:block;max-width:100%;height:auto;border:1px solid #e3e7ec;border-radius:6px"></a>'
        . '<div style="font-size:12px;margin-top:4px"><a href="' . $e($p['url']) . '" style="color:#5b6675">Voir l\'image en grand</a></div></div>';
    // « [Image 2] » dans le texte : l'image à cet endroit ; les autres à la fin du message.
    $corps = '';
    $placees = [];
    foreach (preg_split('/(\[\s*image\s*\d+\s*\])/iu', preg_replace('/\n?(\[\s*image\s*\d+\s*\])\n?/iu', '$1', $message), -1, PREG_SPLIT_DELIM_CAPTURE) as $bout) {
        if (preg_match('/^\[\s*image\s*(\d+)\s*\]$/iu', $bout, $m) && isset($parN[(int) $m[1]]) && !isset($placees[(int) $m[1]])) {
            $corps .= $bloc($parN[(int) $m[1]]);
            $placees[(int) $m[1]] = true;
        } elseif ($bout !== '') {
            $corps .= nl2br($e($bout));
        }
    }
    foreach ($parN as $n => $p) {
        if (!isset($placees[$n])) {
            $corps .= $bloc($p);
        }
    }
    // Fichiers (tout type) : joints à l'e-mail par Make tant que l'ensemble reste raisonnable, et toujours
    // téléchargeables par un lien (le lien de suivi du client ne donne que les fichiers qu'on lui a envoyés).
    $poidsTxt = fn(int $o) => $o >= 1048576 ? str_replace('.', ',', (string) round($o / 1048576, 1)) . ' Mo' : max(1, (int) round($o / 1024)) . ' Ko';
    $docsN = array_map(fn($d) => $d + ['url' => $lienClient . '&piece=' . $d['id']], $docs);
    $poidsTotal = array_sum(array_map(fn($im) => strlen($im['contenu']), $imgs)) + array_sum(array_column($docs, 'taille'));
    $joindre = $poidsTotal <= (float) (ma_param($db, 'rep_reponse_pj_max_mo', '15') ?: 15) * 1048576;
    if ($docsN) {
        $corps .= '<div style="margin:18px 0 0;padding:12px 14px;background:#f5f7f9;border-radius:8px">'
            . '<div style="font-weight:600;margin-bottom:6px">' . (count($docsN) > 1 ? 'Fichiers joints' : 'Fichier joint') . '</div>'
            . implode('', array_map(fn($d) => '<div style="margin:2px 0">&#128206; <a href="' . $e($d['url']) . '" style="color:#0f2f52">' . $e($d['nom'])
                . '</a> <span style="' . $gris . ';font-size:13px">(' . $poidsTxt($d['taille']) . ')</span></div>', $docsN))
            . '<div style="margin-top:6px;font-size:13px;' . $gris . '">' . ($joindre
                ? (count($docsN) > 1 ? 'Joints à cet e-mail, et aussi téléchargeables avec ces liens.' : 'Joint à cet e-mail, et aussi téléchargeable avec ce lien.')
                : 'Trop volumineux pour être joints à l\'e-mail : cliquez sur ' . (count($docsN) > 1 ? 'chaque nom' : 'le nom') . ' pour télécharger.') . '</div></div>';
    }
    $html = '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"></head><body style="margin:0;padding:16px;background:#ffffff">'
        . '<div style="max-width:640px;font-family:\'Segoe UI\',Helvetica,Arial,sans-serif;font-size:15px;line-height:1.6;color:#1c2431">'
        . '<div>' . $corps . '</div>'
        . '<p style="margin:22px 0 0"><b>' . $e($nom) . '</b><br><span style="' . $gris . '">'
        . $e(trim((string) ($c['fonction'] ?? '')) !== '' ? $c['fonction'] . ' — Multiair France' : 'Multiair France') . '</span><br>'
        . '<span style="' . $gris . '">Standard : ' . $e($standard) . '</span></p>'
        . '<p style="margin:18px 0 0;padding-top:10px;border-top:1px solid #e3e7ec;font-size:13px;' . $gris . '">Demande n° ' . $id
        . ' · Pour nous répondre, répondez simplement à cet e-mail. · <a href="' . $e(ma_rep_liens($db, $dem)['client']) . '" style="color:#0f2f52">Suivre ma demande</a></p>'
        . ($citation !== '' ? '<div style="margin-top:16px;padding:10px 14px;border-left:3px solid #d5dbe2;font-size:13px;' . $gris . '">'
            . ($orig ? 'Votre message' . (!empty($orig['date']) ? ' du ' . $e(ma_date_fr($orig['date'])) : '') : 'Votre demande') . ' :<br>' . nl2br($e($citation)) . '</div>' : '')
        . '</div></body></html>';
    $payload = [
        'evenement' => 'reponse', 'demande_id' => $id, 'service' => $dem['service'] ?? '', 'contact' => $dem['contact'] ?? '',
        'societe' => $dem['societe'] ?? '', 'tel' => '', 'mobile' => false, 'texte' => '',
        'email' => $client, 'cc' => $copie, 'objet' => $objet, 'html' => $html,
        'in_reply_to' => trim((string) ($orig['message_id'] ?? '')), 'lien' => ma_rep_liens($db, $dem)['client'],
    ];
    if (($parN || $docsN) && $joindre) {
        // Pour Make : chaque image et chaque fichier est téléchargé depuis la plateforme et joint à l'e-mail.
        $payload['pieces'] = array_values(array_merge(array_map(fn($p) => ['nom' => $p['nom'], 'url' => $p['url']], array_values($parN)),
            array_map(fn($d) => ['nom' => $d['nom'], 'url' => $d['url']], $docsN)));
    }
    // Fichiers marqués « envoyés au client » AVANT l'appel : Make les télécharge aussitôt par le lien du client.
    $nouveaux = array_column(array_filter($docsN, fn($d) => empty($d['envoye_client_at'])), 'id');
    if ($docsN) {
        $marque = $db->prepare('UPDATE rep_pieces SET envoye_client_at = COALESCE(envoye_client_at, ?) WHERE id = ?');
        foreach ($docsN as $d) {
            $marque->execute([$now, $d['id']]);
        }
    }
    $statut = ma_webhook_suivi($db, $payload);
    if ($statut !== 'envoyé') {
        ma_rep_pieces_retirer($db, array_column($parN, 'id'));
        $annule = $db->prepare('UPDATE rep_pieces SET envoye_client_at = NULL WHERE id = ?');
        foreach ($nouveaux as $pid) {
            $annule->execute([$pid]);
        }
        throw new RuntimeException('La réponse n\'est pas partie (' . $statut . ') : réessayez dans un instant');
    }
    $envois = [['canal' => 'E-mail', 'a' => $client]];
    if ($copie !== '') {
        $envois[] = ['canal' => 'E-mail', 'a' => $copie, 'role' => 'copie'];
    }
    $nbImg = count($parN);
    $nbDoc = count($docsN);
    ma_rep_evenement($db, $id, 'reponse', $nom, 'plateforme', 'Réponse envoyée au client — « ' . $objet . ' »'
        . ($nbImg ? ' — ' . $nbImg . ' image' . ($nbImg > 1 ? 's' : '') : '')
        . ($nbDoc ? ' — ' . $nbDoc . ' fichier' . ($nbDoc > 1 ? 's' : '') . ' : ' . implode(', ', array_column($docsN, 'nom'))
            . ($joindre ? '' : ' (lien de téléchargement, trop lourd pour être joint)') : ''),
        ['texte' => $message, 'envois' => $envois, 'envoi' => $statut, 'images' => array_values(array_map(fn($p) => ['piece_id' => $p['id'], 'nom' => $p['nom']], $parN)),
            'fichiers' => array_values(array_map(fn($d) => ['piece_id' => $d['id'], 'nom' => $d['nom'], 'taille' => $d['taille']], $docsN)), 'joints' => $joindre]);
    // Répondre, c'est prendre la demande en charge (sans second e-mail au client).
    if (($dem['statut'] ?? '') === 'a_traiter') {
        $db->prepare("UPDATE rep_demandes SET statut = 'en_cours', pris_at = COALESCE(pris_at, ?), pris_par = COALESCE(NULLIF(pris_par, ''), ?) WHERE id = ?")
            ->execute([$now, $nom, $id]);
        ma_rep_evenement($db, $id, 'prise_en_charge', $nom, 'plateforme', 'Prise en charge par ' . $nom . ' (en répondant au client)', []);
        $q2 = $db->prepare('SELECT * FROM rep_demandes WHERE id = ?');
        $q2->execute([$id]);
        ma_rep_prevenir_prise($db, $q2->fetch() ?: $dem, $nom);
    }
    $db->prepare('INSERT INTO executions_log(scenario, date, statut, type_evenement, resume) VALUES (?,?,?,?,?)')
        ->execute(['repondeur', $now, 'ok', 'reponse_client', 'Demande ' . $id . ' : réponse de ' . $nom . ' envoyée à ' . $client . ($copie !== '' ? ' (copie ' . $copie . ')' : '')]);
    $st = $db->prepare('SELECT * FROM rep_demandes WHERE id = ?');
    $st->execute([$id]);
    return ['demande' => $st->fetch(), 'objet' => $objet, 'copie' => $copie, 'envoi' => $statut, 'fichiers' => $nbDoc, 'joints' => $joindre];
}

/**
 * Fait avancer une demande : prise en charge, rappel prévu, traitée, commentaire. Même logique
 * depuis le tableau de bord et depuis la page interne ; le client est prévenu à chaque étape.
 */
function ma_rep_avancer(PDO $db, int $id, array $chg, string $par = '', string $via = 'plateforme'): array
{
    $st = $db->prepare('SELECT * FROM rep_demandes WHERE id = ?');
    $st->execute([$id]);
    $avant = $st->fetch();
    if (!$avant) {
        throw new RuntimeException('Demande introuvable');
    }
    $now = ma_now();
    $maj = [];
    $evenements = [];
    $statut = $chg['statut'] ?? null;
    if ($statut === 'en_cours' && $avant['statut'] !== 'en_cours') {
        $maj['statut'] = 'en_cours';
        $maj['pris_at'] = $avant['pris_at'] ?: $now;
        if (trim((string) ($chg['pris_par'] ?? $par)) !== '') {
            $maj['pris_par'] = trim((string) ($chg['pris_par'] ?? $par));
        }
        $evenements[] = 'prise_en_charge';
    } elseif ($statut === 'traite' && $avant['statut'] !== 'traite') {
        $maj['statut'] = 'traite';
        $maj['traite_at'] = $now;
        $maj['traite_par'] = trim((string) ($chg['traite_par'] ?? $par)) ?: null;
        $evenements[] = 'traitee';
    } elseif ($statut === 'a_traiter' && $avant['statut'] !== 'a_traiter') {
        $maj['statut'] = 'a_traiter';
    }
    foreach (['pris_par', 'traite_par'] as $c) {
        if (!array_key_exists($c, $maj) && array_key_exists($c, $chg) && trim((string) $chg[$c]) !== (string) $avant[$c]) {
            $maj[$c] = trim((string) $chg[$c]) ?: null;
        }
    }
    if (array_key_exists('rappel_prevu', $chg)) {
        $r = trim((string) $chg['rappel_prevu']);
        $r = $r === '' ? null : date('Y-m-d H:i:s', strtotime(str_replace('T', ' ', $r)) ?: time());
        if ($r !== $avant['rappel_prevu']) {
            $maj['rappel_prevu'] = $r;
            if ($r && !$evenements) {
                $evenements[] = 'rappel';
            }
        }
    }
    if (trim((string) ($chg['note'] ?? '')) !== '') {
        $ligne = '[' . date('d/m H:i') . ($par !== '' ? ' — ' . $par : '') . '] ' . trim((string) $chg['note']);
        $maj['commentaire'] = trim(((string) $avant['commentaire']) . "\n" . $ligne);
    }
    if ($maj) {
        $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($maj)));
        $db->prepare("UPDATE rep_demandes SET $sets WHERE id = ?")->execute([...array_values($maj), $id]);
    }
    $st->execute([$id]);
    $apres = $st->fetch();
    // Historique : ce qui a changé, par qui, depuis où.
    $qui = $par !== '' ? $par : null;
    if (isset($maj['statut'])) {
        $libelle = ['en_cours' => 'Prise en charge' . (!empty($maj['pris_par']) ? ' par ' . $maj['pris_par'] : ''),
            'traite' => 'Marquée traitée', 'a_traiter' => 'Remise à traiter'][$maj['statut']];
        ma_rep_evenement($db, $id, ['en_cours' => 'prise_en_charge', 'traite' => 'traitee', 'a_traiter' => 'rouverte'][$maj['statut']],
            $qui, $via, $libelle, ['statut_avant' => $avant['statut'], 'statut_apres' => $maj['statut']]);
    } elseif (isset($maj['pris_par'])) {
        ma_rep_evenement($db, $id, 'modifiee', $qui, $via, 'Pris en charge par : ' . ($maj['pris_par'] ?? '—'), []);
    }
    if (array_key_exists('rappel_prevu', $maj)) {
        ma_rep_evenement($db, $id, 'rappel', $qui, $via, $maj['rappel_prevu'] ? 'Rappel prévu ' . ma_date_fr($maj['rappel_prevu']) : 'Rappel prévu retiré', []);
    }
    if (trim((string) ($chg['note'] ?? '')) !== '') {
        ma_rep_evenement($db, $id, 'note', $qui, $via, 'Note interne', ['texte' => trim((string) $chg['note'])]);
    }
    foreach ($evenements as $e) {
        ma_rep_notifier_client($db, $apres, $e);
    }
    // Prise en charge d'une demande « à traiter » : les autres destinataires sont prévenus.
    if (($maj['statut'] ?? '') === 'en_cours' && $avant['statut'] === 'a_traiter') {
        ma_rep_prevenir_prise($db, $apres, (string) ($apres['pris_par'] ?: $par));
        ma_rep_prevenir_transfereur($db, $apres, 'prise_en_charge', (string) ($apres['pris_par'] ?: $par));
    }
    // Demande transférée puis traitée : celui qui l'a transférée le sait.
    if (($maj['statut'] ?? '') === 'traite') {
        ma_rep_prevenir_transfereur($db, $apres, 'traitee', (string) ($apres['traite_par'] ?: $par));
    }
    if ($maj) {
        $db->prepare('INSERT INTO executions_log(scenario, date, statut, type_evenement, resume) VALUES (?,?,?,?,?)')
            ->execute(['repondeur', $now, 'info', 'demande_mise_a_jour', 'Demande ' . $id . ' : ' . implode(', ', array_keys($maj))
                . ($par !== '' ? ' (par ' . $par . ')' : '')]);
    }
    return $apres;
}

// ------------------------------------------------------------------ Équipe, responsables de service, accès
// L'annuaire du routage est aussi l'équipe de la plateforme. Chaque personne a un service (sav,
// commerce, finance, direction) et un accès : admin (tout, réglages compris), sav, commerce ou
// finance (les demandes de ce service), ou aucun. Les boîtes partagées n'ont jamais d'accès.

const MA_SERVICES = ['sav' => 'SAV', 'commerce' => 'Commerce', 'finance' => 'Finance', 'rh' => 'RH', 'direction' => 'Direction'];
/** Responsables de repli (clé => paramètre). « rh » reçoit les candidatures et sujets RH. */
const MA_RESPONSABLES = ['sav' => 'resp_sav', 'finance' => 'resp_finance', 'commercial' => 'resp_commerce',
    'autre' => 'resp_indetermine', 'rh' => 'resp_rh'];

/** La demande parle-t-elle de recrutement (candidature, CV, stage, alternance…) ? */
function ma_est_rh(array $d): bool
{
    $t = str_replace(['’', '`'], "'", ma_plat(implode(' ', [$d['besoin_resume'] ?? '', $d['resume'] ?? '', $d['nature'] ?? ''])));
    // « mode d'emploi » ou « stage de formation produit » ne sont pas des sujets RH : on cherche des mots précis.
    return (bool) preg_match("/\\b(candidatures?|recrutements?|recrute[rz]?|cv|curriculum|embauches?|postuler|postule|stagiaires?"
        . "|stage (de fin d'etudes|en entreprise|d'observation)|alternance|alternant|apprentie?s?|apprentissage|ressources humaines|rh|job)\\b"
        . "|(offre|demande|recherche) d'emploi/u", $t);
}
const MA_ACCES = ['admin' => 'Administrateur', 'sav' => 'Service SAV', 'commerce' => 'Service Commerce', 'finance' => 'Service Finance', 'rh' => 'Service RH',
    // Boîte partagée (ou personne) qui ne voit que les demandes qui lui sont envoyées ou transférées.
    'boite' => 'Ses demandes seulement'];

/** Service d'une personne : celui qui est renseigné, sinon celui de son rôle de routage. */
function ma_contact_service(array $c): string
{
    $s = ma_plat($c['service'] ?? null);
    if (isset(MA_SERVICES[$s])) {
        return $s;
    }
    return ['finance' => 'finance', 'backoffice' => 'sav', 'rso' => 'sav', 'cta' => 'sav',
        'boite' => 'commerce', 'direct_projet' => 'commerce', 'direction' => 'direction'][ma_plat($c['role'] ?? null)] ?? '';
}

/** Service d'une demande (SAV, COMMERCIAL, FINANCE, AUTRE) pour un accès (sav, commerce, finance). */
function ma_acces_service_demande(string $acces): ?string
{
    return ['sav' => 'SAV', 'commerce' => 'COMMERCIAL', 'finance' => 'FINANCE', 'rh' => 'RH'][$acces] ?? null;
}

/** Équipe de départ : les accès et les responsables de service convenus avec Multiair. */
function ma_equipe_initiale(PDO $db): void
{
    $trouver = function (string $email, string $nomDebut = '') use ($db): ?array {
        $st = $db->prepare('SELECT * FROM rep_contacts WHERE lower(email) = lower(?) LIMIT 1');
        $st->execute([$email]);
        $c = $st->fetch();
        if (!$c && $nomDebut !== '') {
            $st = $db->prepare("SELECT * FROM rep_contacts WHERE nom LIKE ? AND role != 'boite' ORDER BY id LIMIT 1");
            $st->execute([$nomDebut . '%']);
            $c = $st->fetch();
        }
        return $c ?: null;
    };
    $poser = function (array $v, string $email, string $nomDebut = '') use ($db, $trouver): int {
        $c = $trouver($email, $nomDebut);
        if ($c) {
            $maj = ['email' => $c['email'] ?: $email];
            foreach ($v as $k => $x) {
                // On complète sans écraser ce qui a déjà été saisi dans la page.
                if ($k === 'nom' || trim((string) ($c[$k] ?? '')) === '') {
                    $maj[$k] = $x;
                }
            }
            $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($maj)));
            $db->prepare("UPDATE rep_contacts SET $sets WHERE id = ?")->execute([...array_values($maj), $c['id']]);
            return (int) $c['id'];
        }
        $v += ['role' => 'membre', 'actif' => 1];
        $v['email'] = $email;
        $cols = array_keys($v);
        $db->prepare('INSERT INTO rep_contacts(' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_values($v));
        return (int) $db->lastInsertId();
    };
    $ids = [];
    $ids['cyril'] = $poser(['nom' => 'Cyril Mortier', 'role' => 'direction', 'service' => 'direction', 'acces' => 'admin', 'fonction' => 'Direction'], 'cyril.mortier@airwco.com');
    $poser(['nom' => 'Marco Carraro', 'role' => 'direction', 'service' => 'direction', 'acces' => 'admin', 'fonction' => 'Direction'], 'marco.carraro@airwco.com');
    $poser(['nom' => 'Eric Rouhier', 'role' => 'direction', 'service' => 'direction', 'acces' => 'admin', 'fonction' => 'Direction'], 'eric.rouhier@multiairfrance.fr');
    $poser(['nom' => 'Eric Audon', 'role' => 'direction', 'service' => 'direction', 'acces' => 'admin', 'fonction' => 'Direction'], 'eric.audon@airwco.com');
    $ids['julien'] = $poser(['nom' => 'Julien Jardin', 'service' => 'sav', 'acces' => 'sav', 'fonction' => 'Back-office SAV'], 'julien.jardin@airwco.com', 'Julien');
    $poser(['nom' => 'Marien Guirauton', 'service' => 'sav', 'acces' => 'sav', 'fonction' => 'Back-office SAV'], 'marien.guirauton@airwco.com', 'Marien');
    $ids['sandrine'] = $poser(['nom' => 'Sandrine Gallardo', 'service' => 'finance', 'acces' => 'finance', 'fonction' => 'Comptabilité'], 'sandrine.gallardo@airwco.com');
    $ids['stephanie'] = $poser(['nom' => 'Stéphanie Leblanc', 'service' => 'commerce', 'acces' => 'commerce', 'fonction' => 'Commerce'], 'stephanie.leblanc@airwco.com');
    // Les RSO voient tout le SAV (congés, absences) ; les boîtes et les agents externes n'ont pas d'accès.
    $db->exec("UPDATE rep_contacts SET service = 'sav', acces = COALESCE(NULLIF(acces, ''), 'sav'), fonction = COALESCE(NULLIF(fonction, ''), 'RSO') WHERE role = 'rso'");
    $db->exec("UPDATE rep_contacts SET service = 'sav', fonction = COALESCE(NULLIF(fonction, ''), 'CTA ABAC') WHERE role = 'cta'");
    $db->exec("UPDATE rep_contacts SET service = 'finance' WHERE role = 'finance' AND (service IS NULL OR service = '')");
    $db->exec("UPDATE rep_contacts SET service = 'commerce' WHERE role IN ('boite', 'direct_projet') AND (service IS NULL OR service = '')");
    $ins = $db->prepare('INSERT OR REPLACE INTO parametres(cle, valeur) VALUES (?, ?)');
    foreach (['resp_sav' => 'julien', 'resp_finance' => 'sandrine', 'resp_commerce' => 'stephanie', 'resp_indetermine' => 'cyril'] as $cle => $qui) {
        if (ma_param($db, $cle) === '') {
            $ins->execute([$cle, (string) $ids[$qui]]);
        }
    }
}

/** Les quatre responsables : reçoivent ce que rien d'autre n'attribue. Clés : sav, finance, commercial, autre. */
function ma_responsables(PDO $db): array
{
    $out = [];
    foreach (MA_RESPONSABLES as $svc => $cle) {
        $id = (int) ma_param($db, $cle, '0');
        $st = $db->prepare('SELECT * FROM rep_contacts WHERE id = ?');
        $st->execute([$id]);
        $out[$svc] = $st->fetch() ?: null;
    }
    return $out;
}

/** Utilisateur connecté (session), ou null. */
function ma_user(): ?array
{
    if (!ma_is_logged()) {
        return null;
    }
    // Sessions ouvertes avant les comptes nominatifs : l'identifiant du fichier de configuration est administrateur.
    return $_SESSION['ma_user'] ?? ['id' => 0, 'nom' => (string) ($_SESSION['ma_login'] ?? 'admin'), 'email' => '', 'acces' => 'admin'];
}

/**
 * Relit la fiche de la personne connectée : un changement d'accès (passage administrateur, autre service)
 * s'applique tout de suite, sans se reconnecter ; une personne désactivée ou sans accès est déconnectée.
 */
function ma_user_actualiser(PDO $db): ?array
{
    $u = ma_user();
    if (!$u || (int) ($u['id'] ?? 0) <= 0) {
        return $u; // identifiant de secours de config.php : toujours administrateur
    }
    $st = $db->prepare('SELECT id, nom, email, acces, actif FROM rep_contacts WHERE id = ?');
    $st->execute([(int) $u['id']]);
    $c = $st->fetch();
    if (!$c || !(int) $c['actif'] || !isset(MA_ACCES[(string) $c['acces']])) {
        $_SESSION = [];
        session_destroy();
        return null;
    }
    $cnx = (int) ($_SESSION['ma_cnx'] ?? 0);
    if ($cnx > 0) {
        $q = $db->prepare('SELECT fin_at, vu_at, via FROM rep_connexions WHERE id = ?');
        $q->execute([$cnx]);
        $x = $q->fetch();
        if ($x && !$x['fin_at'] && $x['via'] === 'mot_de_passe' && $c['acces'] !== 'admin') {
            // Connecté par mot de passe sans être administrateur : il passe au lien e-mail.
            $db->prepare("UPDATE rep_connexions SET fin_at = ?, fin_par = 'mot de passe réservé aux administrateurs' WHERE id = ?")
                ->execute([ma_now(), $cnx]);
            $x['fin_at'] = ma_now();
        }
        if ($x && $x['fin_at']) {
            // Appareil déconnecté depuis « Équipe et accès ».
            $_SESSION = [];
            session_destroy();
            return null;
        }
        if ($x && (string) $x['vu_at'] < date('Y-m-d H:i:s', time() - 300)) {
            $db->prepare('UPDATE rep_connexions SET vu_at = ? WHERE id = ?')->execute([ma_now(), $cnx]);
        }
    }
    $frais = ['id' => (int) $c['id'], 'nom' => (string) $c['nom'], 'email' => (string) $c['email'], 'acces' => (string) $c['acces']];
    if ($frais !== $u) {
        $_SESSION['ma_user'] = $frais;
    }
    return $frais;
}

/**
 * « Voir comme » : un administrateur voit la plateforme exactement comme une personne de l'équipe (ses
 * demandes, ses pages, ses compteurs), en lecture seule. Rend le compte de cette personne, sinon null.
 */
function ma_voir_comme(PDO $db, ?array $admin): ?array
{
    $id = (int) ($_SESSION['ma_voir_comme'] ?? 0);
    if (!$id) {
        return null;
    }
    $st = $db->prepare('SELECT id, nom, email, acces, actif FROM rep_contacts WHERE id = ?');
    $st->execute([$id]);
    $c = $st->fetch();
    if (($admin['acces'] ?? '') !== 'admin' || !$c || !(int) $c['actif'] || !isset(MA_ACCES[(string) $c['acces']]) || $c['acces'] === 'admin') {
        unset($_SESSION['ma_voir_comme']);
        return null;
    }
    return ['id' => (int) $c['id'], 'nom' => (string) $c['nom'], 'email' => (string) $c['email'], 'acces' => (string) $c['acces'],
        'apercu_par' => (string) ($admin['nom'] ?? 'Administrateur')];
}

/** Équipe à qui transférer une demande, par groupe : [groupe => [contact…]] (personnes et boîtes joignables par e-mail). */
function ma_rep_cibles_transfert(PDO $db, array $dem): array
{
    $actifs = array_values(array_filter($db->query('SELECT * FROM rep_contacts WHERE actif = 1 ORDER BY nom')->fetchAll(),
        fn($c) => (bool) ma_liste_emails($c['email'] ?? null)));
    $boite = fn($c) => ($c['role'] ?? '') === 'boite' || preg_match('/bo[iî]te partag/iu', (string) ($c['commentaire'] ?? ''));
    $groupes = [];
    // Secteur du client : ceux qui couvrent son département passent en tête.
    $dep = strtoupper((string) (ma_departement((string) ($dem['code_postal'] ?? ''), (string) ($dem['departement'] ?? '')) ?? ''));
    if ($dep !== '') {
        $secteur = array_values(array_filter($actifs, fn($c) => !$boite($c) && in_array($dep, array_map(fn($x) => strlen($x) === 1 ? '0' . $x : $x,
            array_filter(array_map('trim', preg_split('/[,;\s]+/', strtoupper((string) ($c['departements'] ?? ''))) ?: []))), true)));
        if ($secteur) {
            $groupes['Secteur du client (département ' . $dep . ')'] = $secteur;
        }
    }
    $resp = [];
    $noms = ['sav' => 'Responsable SAV', 'finance' => 'Responsable compta / finance', 'commercial' => 'Responsable commerce', 'autre' => 'Sujets indéterminés', 'rh' => 'Ressources humaines'];
    foreach (ma_responsables($db) as $k => $r) {
        if ($r && ($c = current(array_filter($actifs, fn($x) => (int) $x['id'] === (int) $r['id'])))) {
            $resp[] = $c + ['libelle' => ($noms[$k] ?? $k) . ' (' . $c['nom'] . ')'];
        }
    }
    if ($resp) {
        $groupes['Responsables de service'] = $resp;
    }
    foreach (['finance' => 'Finance', 'sav' => 'SAV', 'commerce' => 'Commerce', 'rh' => 'RH', 'direction' => 'Direction'] as $s => $t) {
        $l = array_values(array_filter($actifs, fn($c) => !$boite($c) && ma_contact_service($c) === $s));
        if ($l) {
            $groupes[$t] = $l;
        }
    }
    $b = array_values(array_filter($actifs, $boite));
    if ($b) {
        $groupes['Boîtes partagées'] = $b;
    }
    return $groupes;
}

/** Vérifie un identifiant (e-mail, ou l'identifiant de secours de config.php) et un mot de passe. */
function ma_verifier_connexion(PDO $db, string $login, string $pass): ?array
{
    $cfg = ma_config();
    $login = trim($login);
    if ($login !== '' && hash_equals((string) $cfg['login'], $login) && hash_equals((string) $cfg['password'], $pass)) {
        return ['id' => 0, 'nom' => 'Administrateur', 'email' => '', 'acces' => 'admin'];
    }
    if (!str_contains($login, '@') || $pass === '') {
        return null;
    }
    // Mot de passe : administrateurs seulement (décision de Cyril, 17/11). Les autres reçoivent un lien par e-mail.
    $st = $db->prepare("SELECT * FROM rep_contacts WHERE lower(email) = lower(?) AND actif = 1 AND acces = 'admin'
        AND mdp_hash IS NOT NULL AND mdp_hash != '' LIMIT 1");
    $st->execute([$login]);
    $c = $st->fetch();
    if (!$c || !password_verify($pass, (string) $c['mdp_hash'])) {
        return null;
    }
    $db->prepare('UPDATE rep_contacts SET derniere_connexion = ? WHERE id = ?')->execute([ma_now(), $c['id']]);
    return ['id' => (int) $c['id'], 'nom' => (string) $c['nom'], 'email' => (string) $c['email'], 'acces' => (string) $c['acces']];
}

/** « Windows · Edge », « iPhone · Safari » : de quoi reconnaître un appareil, sans adresse IP. */
function ma_appareil(string $ua): string
{
    $os = match (true) {
        str_contains($ua, 'iPhone') => 'iPhone', str_contains($ua, 'iPad') => 'iPad', str_contains($ua, 'Android') => 'Android',
        str_contains($ua, 'Windows') => 'Windows', str_contains($ua, 'Mac OS') => 'Mac', str_contains($ua, 'Linux') => 'Linux', default => 'Appareil',
    };
    $nav = match (true) {
        str_contains($ua, 'Edg/') => 'Edge', str_contains($ua, 'OPR/') => 'Opera', str_contains($ua, 'Firefox/') => 'Firefox',
        str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS/') => 'Chrome', str_contains($ua, 'Safari/') => 'Safari', default => 'navigateur',
    };
    return $os . ' · ' . $nav;
}

/** Appareils encore connectés à un compte (activité dans la durée de session, pas déconnectés). */
function ma_connexions_actives(PDO $db, ?int $contactId = null): array
{
    $jours = (int) (ma_config()['session_days'] ?? 30);
    $st = $db->prepare('SELECT * FROM rep_connexions WHERE fin_at IS NULL AND vu_at >= ?' . ($contactId ? ' AND contact_id = ?' : '') . ' ORDER BY vu_at DESC');
    $st->execute($contactId ? [date('Y-m-d H:i:s', time() - $jours * 86400), $contactId] : [date('Y-m-d H:i:s', time() - $jours * 86400)]);
    return $st->fetchAll();
}

function ma_ouvrir_session(array $u, string $via = 'mot_de_passe', ?string $prenom = null): void
{
    ma_session_start();
    session_regenerate_id(true);
    $_SESSION['ma_auth'] = true;
    $_SESSION['ma_login'] = $u['email'] ?: 'admin';
    $_SESSION['ma_user'] = $u;
    // Un appareil de plus pour ce compte (pas pour l'accès de secours de config.php).
    if ((int) ($u['id'] ?? 0) > 0) {
        try {
            $db = ma_db();
            $prenom = trim((string) $prenom);
            $db->prepare('INSERT INTO rep_connexions(contact_id, prenom, appareil, via, created_at, vu_at) VALUES (?,?,?,?,?,?)')
                ->execute([(int) $u['id'], $prenom !== '' ? mb_substr($prenom, 0, 40) : null, ma_appareil((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), $via, ma_now(), ma_now()]);
            $_SESSION['ma_cnx'] = (int) $db->lastInsertId();
        } catch (Throwable $e) {
            // le suivi des appareils ne doit jamais empêcher de se connecter
        }
    }
}

/** Envoi par le scénario Make « Suivi client » (e-mail ; WhatsApp seulement si mobile = true). */
function ma_webhook_suivi(PDO $db, array $payload): string
{
    return ma_webhook_post(ma_param($db, 'rep_webhook_suivi'), $payload);
}

/**
 * Relance à 10 min d'une fiche en attente de validation WhatsApp : Make attend puis vérifie cette fiche.
 * Au passage, les fiches restées en attente plus de 30 min sans relance programmée (webhook injoignable)
 * sont reprogrammées : pas de scénario qui tourne à vide pour ça.
 */
function ma_rep_programmer_relances(PDO $db, ?int $ficheId = null): void
{
    $wh = ma_param($db, 'rep_webhook_relance');
    if ($wh === '') {
        return;
    }
    $ids = $ficheId ? [$ficheId] : [];
    $q = $db->prepare("SELECT id FROM rep_fiches WHERE statut = 'En attente' AND relance_programmee_at IS NULL AND created_at <= ? AND created_at >= ? ORDER BY id LIMIT 10");
    $q->execute([date('Y-m-d H:i:s', time() - 1800), date('Y-m-d H:i:s', time() - 7 * 86400)]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $ids[] = (int) $id;
    }
    foreach (array_unique($ids) as $id) {
        $r = ma_webhook_post($wh, ['fiche_id' => $id, 'attente_min' => 10]);
        if ($r === 'envoyé') {
            $db->prepare('UPDATE rep_fiches SET relance_programmee_at = ? WHERE id = ?')->execute([ma_now(), $id]);
        } else {
            $db->prepare('INSERT INTO executions_log(scenario, date, statut, type_evenement, resume) VALUES (?,?,?,?,?)')
                ->execute(['repondeur', ma_now(), 'erreur', 'relance_non_programmee', 'Fiche ' . $id . ' : relance 10 min non programmée (' . $r . '), nouvel essai au prochain appel']);
        }
    }
}

/** Appel d'un webhook Make (JSON). Rend « envoyé », « non configuré » ou « échec (code) ». */
function ma_webhook_post(string $webhook, array $payload): string
{
    if ($webhook === '' || !function_exists('curl_init')) {
        return 'non configuré';
    }
    $ch = curl_init($webhook);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    $rep = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $rep !== false && $code >= 200 && $code < 300 ? 'envoyé' : 'échec (' . $code . ')';
}

/**
 * Lien pour choisir son mot de passe (invitation ou mot de passe oublié), valable 7 jours.
 * Seule l'empreinte du jeton est gardée en base. Le lien part par e-mail ; il est aussi rendu
 * à l'administrateur qui invite, pour le transmettre autrement si l'e-mail n'arrive pas.
 */
function ma_compte_lien(PDO $db, array $c, string $motif = 'invitation'): array
{
    $jeton = ma_jeton();
    $db->prepare('UPDATE rep_contacts SET mdp_jeton = ?, mdp_jeton_exp = ? WHERE id = ?')
        ->execute([hash('sha256', $jeton), date('Y-m-d H:i:s', time() + 7 * 86400), $c['id']]);
    $lien = ma_url_base($db) . 'compte.php?j=' . $jeton;
    $prenom = explode(' ', trim((string) $c['nom']))[0] ?? '';
    $invitation = $motif === 'invitation';
    $titre = $invitation ? 'Votre accès à la plateforme Multiair' : 'Choisissez un nouveau mot de passe';
    $phrase = $invitation
        ? 'Un accès à la plateforme des demandes clients Multiair vient d\'être ouvert pour vous (' . (MA_ACCES[$c['acces']] ?? '') . '). Choisissez votre mot de passe pour vous connecter.'
        : 'Vous avez demandé à changer de mot de passe. Si ce n\'est pas vous, ignorez ce message.';
    $html = ma_mail_gabarit([
        'titre' => $titre,
        'corps' => '<p style="margin:0 0 14px">Bonjour ' . htmlspecialchars($prenom, ENT_QUOTES, 'UTF-8') . ',</p><p style="margin:0">' . htmlspecialchars($phrase, ENT_QUOTES, 'UTF-8') . '</p>',
        'bouton' => ['Choisir mon mot de passe', $lien],
        'pied' => 'Ce lien est valable 7 jours. Votre identifiant est votre adresse e-mail : ' . $c['email'] . '.',
    ]);
    $envoi = ma_webhook_suivi($db, ['evenement' => 'compte', 'demande_id' => 0, 'mobile' => false, 'tel' => '',
        'email' => (string) $c['email'], 'objet' => 'Multiair — ' . $titre, 'html' => $html, 'texte' => $titre . ' : ' . $lien, 'lien' => $lien]);
    $db->prepare('INSERT INTO executions_log(scenario, date, statut, type_evenement, resume) VALUES (?,?,?,?,?)')
        ->execute(['plateforme', ma_now(), str_starts_with($envoi, 'échec') ? 'erreur' : 'info', 'compte_' . $motif,
            $c['nom'] . ' — lien ' . ($invitation ? 'd\'invitation' : 'de nouveau mot de passe') . ' : ' . $envoi]);
    return ['lien' => $lien, 'envoi' => $envoi];
}

/** Accès « ses demandes seulement » : l'adresse et le nom qui désignent ses demandes, sinon null. */
function ma_portee_perso(?array $user): ?array
{
    if (($user['acces'] ?? '') !== 'boite') {
        return null;
    }
    return ['email' => strtolower(trim((string) ($user['email'] ?? ''))), 'nom' => trim((string) ($user['nom'] ?? ''))];
}

/** La demande est-elle envoyée (ou transférée) à cette boîte / personne, ou prise par elle ? */
function ma_demande_pour(array $dem, array $p): bool
{
    $adresses = ';' . strtolower(str_replace([',', ' '], [';', ''], ($dem['dest_to'] ?? '') . ';' . ($dem['dest_cc'] ?? ''))) . ';';
    return ($p['email'] !== '' && str_contains($adresses, ';' . $p['email'] . ';'))
        || ($p['nom'] !== '' && in_array($p['nom'], [(string) ($dem['destinataires'] ?? ''), (string) ($dem['pris_par'] ?? '')], true));
}

/** Même règle en SQL, pour les listes : [condition, paramètres]. */
function ma_sql_demandes_pour(array $p): array
{
    return ["(instr(';' || lower(replace(replace(ifnull(dest_to, '') || ';' || ifnull(dest_cc, ''), ',', ';'), ' ', '')) || ';', ?) > 0"
        . ' OR destinataires = ? OR pris_par = ?)', [';' . $p['email'] . ';', $p['nom'], $p['nom']]];
}

/**
 * Lien de connexion sans mot de passe, envoyé à l'adresse du compte (personne ou boîte partagée).
 * Une seule fois ; 30 minutes quand on le demande soi-même, 7 jours pour une invitation.
 */
function ma_connexion_lien(PDO $db, array $c, string $motif = 'demande'): array
{
    $jeton = ma_jeton();
    $invitation = $motif === 'invitation';
    $duree = $invitation ? 7 * 86400 : 1800;
    $db->prepare('UPDATE rep_contacts SET lien_jeton = ?, lien_jeton_exp = ?, lien_envoye_at = ? WHERE id = ?')
        ->execute([hash('sha256', $jeton), date('Y-m-d H:i:s', time() + $duree), ma_now(), $c['id']]);
    $lien = ma_url_base($db) . 'compte.php?c=' . $jeton;
    $boite = ($c['role'] ?? '') === 'boite';
    $prenom = $boite ? '' : (explode(' ', trim((string) $c['nom']))[0] ?? '');
    $jours = (int) (ma_config()['session_days'] ?? 30);
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $phrase = ($invitation
            ? 'Un accès à la plateforme des demandes clients Multiair est ouvert pour ' . ($boite ? 'la boîte ' . $c['nom'] : 'vous')
                . ' (' . (MA_ACCES[$c['acces']] ?? '') . ').'
            : 'Voici le lien pour vous connecter à la plateforme des demandes clients Multiair' . ($boite ? ' avec la boîte ' . $c['nom'] : '') . '.')
        . ' Pas de mot de passe : un clic sur le bouton suffit, et vous restez connecté ' . $jours . ' jours sur cet appareil.';
    $html = ma_mail_gabarit([
        'titre' => $invitation ? 'Votre accès à la plateforme Multiair' : 'Votre lien de connexion',
        'corps' => '<p style="margin:0 0 14px">Bonjour' . ($prenom !== '' ? ' ' . $e($prenom) : '') . ',</p><p style="margin:0">' . $e($phrase) . '</p>'
            . ($boite ? '<p style="margin:14px 0 0">Toute personne qui lit cette boîte peut utiliser ce lien.</p>' : ''),
        'bouton' => ['Me connecter', $lien],
        'pied' => 'Lien valable ' . ($invitation ? '7 jours' : '30 minutes') . ', une seule fois. Pour un nouveau lien : page de connexion, adresse '
            . $c['email'] . '. Si vous n\'avez rien demandé, ignorez ce message.',
    ]);
    $envoi = ma_webhook_suivi($db, ['evenement' => 'compte', 'demande_id' => 0, 'mobile' => false, 'tel' => '',
        'email' => (string) $c['email'], 'objet' => 'Multiair — ' . ($invitation ? 'Votre accès à la plateforme' : 'Votre lien de connexion'),
        'html' => $html, 'texte' => 'Lien de connexion : ' . $lien, 'lien' => $lien]);
    $db->prepare('INSERT INTO executions_log(scenario, date, statut, type_evenement, resume) VALUES (?,?,?,?,?)')
        ->execute(['plateforme', ma_now(), str_starts_with($envoi, 'échec') ? 'erreur' : 'info', 'connexion_lien',
            $c['nom'] . ' — lien de connexion' . ($invitation ? ' (invitation)' : '') . ' : ' . $envoi]);
    return ['lien' => $lien, 'envoi' => $envoi];
}

/** Compte d'un lien de connexion encore valable (jeton en clair), sinon null. */
function ma_connexion_lien_compte(PDO $db, string $jeton): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $jeton)) {
        return null;
    }
    $acces = implode(',', array_map(fn($a) => $db->quote($a), array_keys(MA_ACCES)));
    $st = $db->prepare("SELECT * FROM rep_contacts WHERE lien_jeton = ? AND lien_jeton_exp > ? AND actif = 1 AND acces IN ($acces) LIMIT 1");
    $st->execute([hash('sha256', $jeton), ma_now()]);
    return $st->fetch() ?: null;
}

/** Retire les champs secrets d'une personne avant de l'envoyer à la page. */
function ma_contact_public(array $c): array
{
    $c['a_mot_de_passe'] = trim((string) ($c['mdp_hash'] ?? '')) !== '';
    $c['invitation_en_cours'] = !$c['a_mot_de_passe'] && trim((string) ($c['mdp_jeton'] ?? '')) !== ''
        && (string) ($c['mdp_jeton_exp'] ?? '') > ma_now();
    unset($c['mdp_hash'], $c['mdp_jeton'], $c['mdp_jeton_exp'], $c['lien_jeton'], $c['lien_jeton_exp']);
    $c['service_equipe'] = ma_contact_service($c);
    return $c;
}

// ------------------------------------------------------------------ Gabarit des e-mails
// Un seul gabarit pour tout ce qui part de la plateforme : e-mails à l'équipe, au client, comptes.
// Tableaux et styles en ligne : c'est ce que les messageries affichent de façon fiable.

function ma_mail_gabarit(array $o): string
{
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $police = "font-family:'Segoe UI',Helvetica,Arial,sans-serif";
    $bandeau = !empty($o['bandeau'])
        ? '<tr><td style="background:#b3261e;color:#ffffff;padding:14px 28px;font-weight:700;font-size:16px;' . $police . '">' . $e($o['bandeau']) . '</td></tr>' : '';
    $etiquettes = '';
    foreach ($o['etiquettes'] ?? [] as [$texte, $fond, $couleur]) {
        $etiquettes .= '<span style="display:inline-block;background:' . $fond . ';color:' . $couleur . ';font-size:12px;font-weight:700;padding:4px 10px;border-radius:999px;margin:0 6px 6px 0">' . $e($texte) . '</span>';
    }
    $bouton = '';
    if (!empty($o['bouton'])) {
        [$libelle, $url] = $o['bouton'];
        $bouton = '<tr><td style="padding:4px 28px 8px"><a href="' . $e($url) . '" style="display:block;background:#0f2f52;color:#ffffff;text-align:center;'
            . 'text-decoration:none;font-weight:700;font-size:16px;padding:15px 20px;border-radius:10px;' . $police . '">' . $e($libelle) . '</a></td></tr>';
    }
    return '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
        . '<body style="margin:0;padding:0;background:#eef1f4">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef1f4"><tr><td align="center" style="padding:20px 12px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:14px;overflow:hidden">'
        . '<tr><td style="background:#0f2f52;color:#ffffff;padding:18px 28px;' . $police . '"><span style="font-weight:800;letter-spacing:.06em;font-size:15px">MULTIAIR</span>'
        . (!empty($o['surtitre']) ? '<span style="float:right;font-size:13px;color:#a9bbd0;padding-top:1px">' . $e($o['surtitre']) . '</span>' : '') . '</td></tr>'
        . $bandeau
        . '<tr><td style="padding:26px 28px 8px;color:#1c2431;font-size:15px;line-height:1.6;' . $police . '">'
        . ($etiquettes !== '' ? '<div style="margin-bottom:6px">' . $etiquettes . '</div>' : '')
        . '<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;color:#1c2431">' . $e($o['titre'] ?? '') . '</h1>'
        . ($o['corps'] ?? '') . '</td></tr>'
        . ($o['avancement'] ?? '')
        . ($o['fiche'] ?? '')
        . $bouton
        . (!empty($o['apres']) ? '<tr><td style="padding:8px 28px 4px;color:#5b6675;font-size:13px;line-height:1.6;' . $police . '">' . $o['apres'] . '</td></tr>' : '')
        . '<tr><td style="padding:18px 28px 22px;border-top:1px solid #eef1f4;color:#5b6675;font-size:12px;line-height:1.6;' . $police . '">' . $e($o['pied'] ?? 'Multiair France') . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

/** Tableau « libellé : valeur » sur fond gris, pour les e-mails. Les valeurs vides sont omises. */
function ma_mail_fiche(array $lignes): string
{
    $police = "font-family:'Segoe UI',Helvetica,Arial,sans-serif";
    $html = '';
    foreach ($lignes as [$k, $v, $brut]) {
        if (trim(strip_tags((string) $v)) === '') {
            continue;
        }
        $val = $brut ? $v : nl2br(htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'));
        $html .= '<tr><td style="padding:6px 14px 6px 0;color:#5b6675;font-weight:600;white-space:nowrap;vertical-align:top;width:1%">'
            . htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8') . '</td><td style="padding:6px 0;vertical-align:top">' . $val . '</td></tr>';
    }
    return $html === '' ? '' : '<tr><td style="padding:8px 28px 18px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
        . 'style="background:#f5f7f9;border-radius:12px;font-size:14px;color:#1c2431;' . $police . '"><tr><td style="padding:12px 18px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;' . $police . '">' . $html . '</table></td></tr></table></td></tr>';
}

/** Barre d'avancement Reçue / Prise en charge / Traitée (étape atteinte : 1, 2 ou 3). */
function ma_mail_avancement(int $etape): string
{
    $police = "font-family:'Segoe UI',Helvetica,Arial,sans-serif";
    $cases = '';
    foreach (['Reçue', 'Prise en charge', 'Traitée'] as $i => $t) {
        $fait = $i < $etape;
        $cases .= '<td width="33%" style="padding:0 4px;vertical-align:top"><div style="height:6px;border-radius:3px;background:' . ($fait ? '#1f6b47' : '#dfe4ea') . '"></div>'
            . '<div style="padding-top:8px;font-size:13px;font-weight:700;color:' . ($fait ? '#1f6b47' : '#5b6675') . ';' . $police . '">' . $t . '</div></td>';
    }
    return '<tr><td style="padding:6px 24px 18px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>' . $cases . '</tr></table></td></tr>';
}

// ------------------------------------------------------------------ Historique d'une demande (traçabilité)

function ma_tel_lisible(?string $tel): string
{
    $t = (string) ma_tel($tel);
    $local = preg_match('/^33(\d{9})$/', $t, $m) ? '0' . $m[1] : $t;
    return preg_match('/^0\d{9}$/', $local) ? trim(chunk_split($local, 2, ' ')) : $local;
}

function ma_rep_evenement(PDO $db, int $demandeId, string $type, ?string $qui, string $via, string $resume, array $detail = [], ?string $date = null): void
{
    $db->prepare('INSERT INTO rep_evenements(demande_id, date, type, qui, via, resume, detail) VALUES (?,?,?,?,?,?,?)')
        ->execute([$demandeId, $date ?? ma_now(), $type, $qui, $via, $resume, $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null]);
}

/** Réception et transmission d'une demande qui vient d'être créée : d'où elle vient, à qui elle est partie. */
function ma_rep_evenements_creation(PDO $db, array $dem, array $rt): void
{
    $canal = ma_canal($dem);
    ma_rep_evenement($db, (int) $dem['id'], 'recue', 'Claire', $canal,
        'Demande reçue ' . (MA_CANAUX[$canal][1] ?? '') . (($dem['source'] ?? '') === 'whatsapp_qualifie' ? ', validée par le client sur WhatsApp'
            : (($dem['source'] ?? '') === 'sans_reponse_10min' ? ', sans réponse WhatsApp du client (informations non validées)' : '')),
        ['source' => $dem['source'] ?? null, 'service' => $dem['service'], 'priorite' => $dem['priorite']], $dem['created_at']);
    $envois = [];
    foreach (array_filter(explode(';', (string) $rt['to'])) as $a) {
        $envois[] = ['canal' => 'E-mail', 'a' => $a, 'role' => 'destinataire'];
    }
    foreach (array_filter(explode(';', (string) $rt['cc'])) as $a) {
        $envois[] = ['canal' => 'E-mail', 'a' => $a, 'role' => 'copie'];
    }
    foreach (array_filter(explode(';', (string) $rt['sms'])) as $a) {
        $envois[] = ['canal' => 'SMS', 'a' => ma_tel_lisible($a)];
    }
    $noms = implode(', ', array_map(fn($p) => $p['nom'], $rt['personnes'])) ?: 'adresse de secours';
    ma_rep_evenement($db, (int) $dem['id'], 'transmise', 'Plateforme', 'make', 'Transmise à ' . $noms,
        ['envois' => $envois, 'regle' => $rt['regle_libelle'], 'notes' => $rt['notes'], 'objet' => $rt['objet'], 'sms_texte' => $rt['sms_texte']],
        $dem['created_at']);
}

/**
 * Tout ce qui s'est passé sur une demande, dans l'ordre : les événements enregistrés, la conversation
 * avec Claire (WhatsApp), et, pour les demandes d'avant l'historique, ce que ses champs racontent.
 */
function ma_rep_historique(PDO $db, array $dem): array
{
    $id = (int) $dem['id'];
    $st = $db->prepare('SELECT * FROM rep_evenements WHERE demande_id = ? ORDER BY date, id');
    $st->execute([$id]);
    $ev = array_map(function ($e) {
        $e['detail'] = $e['detail'] ? (json_decode($e['detail'], true) ?: []) : [];
        return $e;
    }, $st->fetchAll());
    $types = array_column($ev, 'type');
    if (!in_array('recue', $types, true)) {
        // Demande antérieure à l'historique : on reconstitue l'essentiel à partir de ses champs.
        $envois = [];
        foreach (array_filter(explode(';', (string) $dem['dest_to'])) as $a) {
            $envois[] = ['canal' => 'E-mail', 'a' => $a, 'role' => 'destinataire'];
        }
        foreach (array_filter(explode(';', (string) $dem['dest_cc'])) as $a) {
            $envois[] = ['canal' => 'E-mail', 'a' => $a, 'role' => 'copie'];
        }
        foreach (array_filter(explode(';', (string) $dem['dest_sms'])) as $a) {
            $envois[] = ['canal' => 'SMS', 'a' => ma_tel_lisible($a)];
        }
        $canal = ma_canal($dem);
        $ev[] = ['date' => $dem['created_at'], 'type' => 'recue', 'qui' => 'Claire', 'via' => $canal, 'resume' => 'Demande reçue ' . (MA_CANAUX[$canal][1] ?? ''), 'detail' => [], 'reconstitue' => true];
        if ($envois) {
            $ev[] = ['date' => $dem['created_at'], 'type' => 'transmise', 'qui' => 'Plateforme', 'via' => 'make',
                'resume' => 'Transmise à ' . ($dem['destinataires'] ?: 'adresse de secours'), 'detail' => ['envois' => $envois, 'regle' => $dem['regle_libelle']], 'reconstitue' => true];
        }
        if (!in_array('prise_en_charge', $types, true) && $dem['pris_at']) {
            $ev[] = ['date' => $dem['pris_at'], 'type' => 'prise_en_charge', 'qui' => $dem['pris_par'], 'via' => null,
                'resume' => 'Prise en charge' . ($dem['pris_par'] ? ' par ' . $dem['pris_par'] : ''), 'detail' => [], 'reconstitue' => true];
        }
        if (!in_array('traitee', $types, true) && $dem['traite_at']) {
            $ev[] = ['date' => $dem['traite_at'], 'type' => 'traitee', 'qui' => $dem['traite_par'], 'via' => null,
                'resume' => 'Marquée traitée', 'detail' => [], 'reconstitue' => true];
        }
        if (!in_array('client_prevenu', $types, true)) {
            $st = $db->prepare("SELECT date, type_evenement, resume, payload FROM executions_log WHERE type_evenement LIKE 'suivi_client_%' AND resume LIKE ?");
            $st->execute(['Demande ' . $id . ' —%']);
            foreach ($st->fetchAll() as $l) {
                $p = json_decode((string) $l['payload'], true) ?: [];
                $ev[] = ['date' => $l['date'], 'type' => 'client_prevenu', 'qui' => 'Plateforme', 'via' => 'make', 'resume' => 'Client prévenu (' . substr($l['type_evenement'], 13) . ')',
                    'detail' => ['texte' => $p['texte'] ?? '', 'envoi' => trim(explode(':', (string) $l['resume'])[1] ?? '')], 'reconstitue' => true];
            }
        }
    }
    // Conversation avec Claire, rattachée à la fiche d'appel.
    if (!empty($dem['fiche_id'])) {
        $st = $db->prepare('SELECT * FROM rep_messages WHERE fiche_id = ? ORDER BY date, id');
        $st->execute([(int) $dem['fiche_id']]);
        foreach ($st->fetchAll() as $m) {
            if (trim((string) $m['message']) !== '') {
                $ev[] = ['date' => $m['date'], 'type' => 'message_client', 'qui' => $dem['contact'] ?: 'Client', 'via' => $m['canal'] ?: 'whatsapp',
                    'resume' => 'Message du client', 'detail' => ['texte' => $m['message']]];
            }
            if (trim((string) $m['reponse']) !== '') {
                $ev[] = ['date' => $m['date'], 'type' => 'reponse_claire', 'qui' => 'Claire', 'via' => $m['canal'] ?: 'whatsapp',
                    'resume' => 'Réponse de Claire', 'detail' => ['texte' => $m['reponse']]];
            }
        }
    }
    // Conversation sur le chat du site : celle de la session du visiteur.
    $st = $db->prepare('SELECT DISTINCT session_id FROM chat_leads WHERE demande_id = ? AND session_id IS NOT NULL AND session_id != \'\'');
    $st->execute([$id]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $sess) {
        $sm = $db->prepare('SELECT * FROM chat_messages WHERE session_id = ? ORDER BY date, id');
        $sm->execute([$sess]);
        foreach ($sm->fetchAll() as $m) {
            if (trim((string) $m['message']) !== '') {
                $ev[] = ['date' => $m['date'], 'type' => 'message_client', 'qui' => $dem['contact'] ?: 'Visiteur', 'via' => 'chat', 'resume' => 'Message du visiteur (chat du site)', 'detail' => ['texte' => $m['message']]];
            }
            if (trim((string) $m['reponse']) !== '') {
                $ev[] = ['date' => $m['date'], 'type' => 'reponse_claire', 'qui' => 'Claire', 'via' => 'chat', 'resume' => 'Réponse de Claire (chat du site)', 'detail' => ['texte' => $m['reponse']]];
            }
        }
    }
    $ordre = ['recue' => 0, 'transmise' => 1, 'client_prevenu' => 2];
    usort($ev, fn($a, $b) => strcmp((string) $a['date'], (string) $b['date']) ?: (($ordre[$a['type']] ?? 5) <=> ($ordre[$b['type']] ?? 5)));
    return $ev;
}

// ------------------------------------------------------------------ Création d'une demande (tous canaux)

/** Insère une ligne en ne gardant que les colonnes qui existent. */
function ma_inserer(PDO $db, string $table, array $data): int
{
    $cols = array_diff(array_column($db->query("PRAGMA table_info($table)")->fetchAll(), 'name'), ['id']);
    $data = array_intersect_key($data, array_flip($cols));
    $keys = array_keys($data);
    $db->prepare("INSERT INTO $table (" . implode(',', $keys) . ') VALUES (' . implode(',', array_fill(0, count($keys), '?')) . ')')
        ->execute(array_values($data));
    return (int) $db->lastInsertId();
}

/**
 * Crée une demande, quel que soit son canal (appel, chat du site, e-mail), et la route vers les bonnes
 * personnes. Options : notifier (prévenir le client, oui par défaut), statut / traite_at / pris_at (reprise
 * d'une demande existante), reprise (texte : la demande vient d'un ancien outil, rien n'a été envoyé).
 */
function ma_rep_creer_demande(PDO $db, array $d, array $opt = []): array
{
    $now = ma_now();
    // Le client rappelle pour annuler une demande (Claire écrit « Annulation de la demande n° 144 ») :
    // elle est close, l'équipe et le client sont prévenus, aucune nouvelle demande n'est créée.
    if (empty($opt['reprise'])) {
        $annulId = (int) ($d['annulation_demande_id'] ?? 0);
        $dit = implode(' ', array_filter([$d['resume'] ?? '', $d['type_panne'] ?? '', $d['besoin_commercial'] ?? '', $d['description'] ?? '']));
        if (!$annulId && preg_match('/annul\w*\s+(?:de\s+|d\W\s*)?(?:la\s+|sa\s+|ma\s+|votre\s+)?demande\s+(?:n\W{0,2}\s*|num[ée]ro\s*)(\d+)/iu', $dit, $m)) {
            $annulId = (int) $m[1];
        }
        if ($annulId && ($x = ma_rep_demande_du_client($db, $annulId, $d))) {
            return ma_rep_relancer($db, $x, $d, 'annulation');
        }
    }
    // Le client rappelle au sujet d'une demande existante (Claire écrit « Relance de la demande n° 37 »).
    if (empty($opt['reprise'])) {
        $relanceId = (int) ($d['relance_demande_id'] ?? 0);
        if (!$relanceId && preg_match('/relance\s+(?:de\s+)?(?:la\s+)?demande\s+n\W{0,2}\s*(\d+)/iu', (string) ($d['resume'] ?? ''), $m)) {
            $relanceId = (int) $m[1];
        }
        if ($relanceId && ($x = ma_rep_demande_du_client($db, $relanceId, $d))) {
            $jours = (int) (ma_param($db, 'rep_reouverture_jours', '15') ?: 15);
            // Le client répond par e-mail (à l'équipe, ou à un de nos messages de suivi pour compléter sa
            // demande) : c'est la suite de la conversation. Son texte va à la personne qui suit la demande ;
            // ni « toujours en cours » au client, ni réouverture automatique.
            if (ma_canal($d) === 'email' && ($x['statut'] !== 'traite' || ma_rep_a_reponse($db, (int) $x['id']))) {
                return ma_rep_relancer($db, $x, $d, 'reponse');
            }
            if ($x['statut'] !== 'traite') {
                return ma_rep_relancer($db, $x, $d, 'relance');
            }
            if (strtotime((string) ($x['traite_at'] ?: $x['created_at'])) >= time() - $jours * 86400) {
                return ma_rep_relancer($db, $x, $d, 'reouverture');
            }
            // Fermée depuis longtemps : nouvelle demande, liée à l'ancienne pour garder le fil.
            $d['demande_liee_id'] = $relanceId;
            $d['resume'] = 'Suite de la demande n° ' . $relanceId . ' (traitée le ' . ma_date_fr($x['traite_at'], false) . '). '
                . trim(preg_replace('/relance\s+(?:de\s+)?(?:la\s+)?demande\s+n\W{0,2}\s*\d+\.?/iu', '', (string) ($d['resume'] ?? '')));
        }
    }
    $svc = strtoupper(ma_plat(ma_str($d['service'] ?? null) ?? ''));
    $map = ['TECHNIQUE' => 'SAV', 'SAV' => 'SAV', 'COMMERCIAL' => 'COMMERCIAL', 'COMMERCE' => 'COMMERCIAL', 'FINANCE' => 'FINANCE',
        'COMPTABILITE' => 'FINANCE', 'COMPTA' => 'FINANCE', 'RH' => 'RH'];
    // Sujet que personne n'a su classer : il part au responsable des sujets indéterminés,
    // sauf une candidature ou un sujet de recrutement, qui va aux RH.
    $d['service'] = $map[$svc] ?? (ma_est_rh($d) ? 'RH' : 'AUTRE');
    $d['canal'] = ma_canal($d);
    $d['priorite'] = $d['service'] === 'SAV'
        && (ma_bool($d['urgence'] ?? ($d['priorite'] ?? false)) || strtoupper((string) ($d['priorite'] ?? '')) === 'URGENT') ? 'URGENT' : 'Normal';
    $tel = ma_tel((string) ($d['tel'] ?? $d['telephone'] ?? ''));
    $d['tel'] = $tel && preg_match('/^\d{9,15}$/', $tel) ? $tel : null;
    $d['societe'] = ma_str($d['societe'] ?? $d['distributeur'] ?? null);
    $d['created_at'] = ma_date($d['date'] ?? ($d['created_at'] ?? null)) ?? $now;
    $d['fiche_id'] = !empty($d['fiche_id']) ? (int) $d['fiche_id'] : null;
    $d['type_panne'] = ma_str($d['type_panne'] ?? $d['description'] ?? null);
    // Une demande créée après la qualification WhatsApp ne connaît que la fiche :
    // on y reprend ce que Claire a recueilli au téléphone (type d'appelant, site, etc.).
    $fiche = null;
    if ($d['fiche_id']) {
        $st = $db->prepare('SELECT * FROM rep_fiches WHERE id = ?');
        $st->execute([$d['fiche_id']]);
        $fiche = $st->fetch() ?: null;
    }
    foreach (['code_postal', 'type_interlocuteur', 'nature', 'type_equipement', 'departement'] as $c) {
        if (trim((string) ($d[$c] ?? '')) === '' && $fiche && trim((string) ($fiche[$c] ?? '')) !== '') {
            $d[$c] = $fiche[$c];
        }
    }
    if (!str_contains((string) ($d['email'] ?? ''), '@')) {
        $d['email'] = $fiche['email'] ?? null;
    }
    // Claire écrit toujours « Site : 69003 » dans son résumé : filet si le champ n'est pas arrivé.
    if (trim((string) ($d['code_postal'] ?? '')) === '' && preg_match('/Site\s*:\s*(\d{5})\b/u', (string) ($d['resume'] ?? ''), $m)) {
        $d['code_postal'] = $m[1];
    }
    // Une demande naît « à traiter » : seul un humain la fait avancer (sauf reprise d'un ancien outil).
    $d['statut'] = $opt['statut'] ?? 'a_traiter';
    foreach (['pris_at', 'pris_par', 'traite_at', 'traite_par'] as $c) {
        if (isset($opt[$c])) {
            $d[$c] = $opt[$c];
        }
    }
    $d['jeton_interne'] = ma_jeton();
    $d['jeton_client'] = ma_jeton();
    // Schéma ou notice demandé au SAV (hors urgence) : demande commerciale, la boîte Devis acquisitions l'envoie.
    if (ma_rep_document_sav($d)) {
        $d['service'] = 'COMMERCIAL';
        $d['besoin_commercial'] = ma_str($d['besoin_commercial'] ?? null) ?? ma_str($d['type_panne'] ?? null);
    }
    $rt = ma_rep_router($db, $d);
    $d['marque_norm'] = $rt['marque'];
    $d['nature'] = $rt['nature'] ?: null;
    $d['type_client'] = $rt['type_client'];
    $d['type_equipement'] = ma_str($d['type_equipement'] ?? null) ?? ($rt['type_equipement'] ?: null);
    $d['departement'] = $rt['departement'] ?? ma_str($d['departement'] ?? null);
    $d['regle_id'] = $rt['regle_id'];
    $d['regle_libelle'] = $rt['regle_libelle'];
    $d['destinataires'] = implode(', ', array_map(fn($p) => $p['nom'], $rt['personnes'])) ?: null;
    $d['dest_to'] = $rt['to'];
    $d['dest_cc'] = $rt['cc'];
    $d['dest_sms'] = $rt['sms'];
    $id = ma_inserer($db, 'rep_demandes', $d);
    if ($d['fiche_id']) {
        $db->prepare("UPDATE rep_fiches SET transmis_at = COALESCE(transmis_at, ?) WHERE id = ?")->execute([$now, $d['fiche_id']]);
    }
    ma_client_rattacher($db, $id);
    $st = $db->prepare('SELECT * FROM rep_demandes WHERE id = ?');
    $st->execute([$id]);
    $cree = $st->fetch();
    if (!empty($opt['reprise'])) {
        ma_rep_evenement($db, $id, 'recue', 'Claire', $cree['canal'], 'Demande reçue ' . (MA_CANAUX[$cree['canal']][1] ?? ''), ['source' => $cree['source']], $cree['created_at']);
        ma_rep_evenement($db, $id, 'modifiee', 'Plateforme', 'plateforme', $opt['reprise'] . ' — attribuée à ' . ($cree['destinataires'] ?: 'personne')
            . ', sans nouvel envoi', ['regle' => $rt['regle_libelle']]);
    } else {
        $db->prepare('INSERT INTO executions_log(scenario, date, statut, type_evenement, resume, payload) VALUES (?,?,?,?,?,?)')
            ->execute([$cree['canal'] === 'chat' ? 'chatbot' : 'repondeur', $now, 'ok', ($rt['urgent'] ? 'urgence_' : 'demande_') . strtolower($cree['service']),
                ($rt['urgent'] ? 'URGENT — ' : '') . ($cree['societe'] ?? '') . ' → ' . ($cree['destinataires'] ?? $rt['to'])
                    . ' [' . $rt['regle_libelle'] . ']' . ($rt['notes'] ? ' — ' . implode(' ; ', $rt['notes']) : ''),
                json_encode(['id' => $id, 'to' => $rt['to'], 'sms' => $rt['sms']], JSON_UNESCAPED_UNICODE)]);
        ma_rep_evenements_creation($db, $cree, $rt);
        if ($opt['notifier'] ?? true) {
            ma_rep_notifier_client($db, $cree, 'recue');
        }
    }
    return ['id' => $id, 'demande' => $cree, 'rt' => $rt, 'liens' => ma_rep_liens($db, $cree)];
}

// ------------------------------------------------------------------ Chatbot du site : chaque lead est une demande

/**
 * Demande de documents d'une machine (notice, certificat, déclaration de conformité, documents
 * réglementaires…) : c'est l'équipe équipement (commande / livraison) qui les fournit, pas la compta.
 * Les documents de pièces (vue éclatée, nomenclature, notice ou liste de pièces) en font partie,
 * mais vont à l'équipe pièces : voir ma_demande_doc_pieces().
 */
function ma_demande_documents(string $texte): bool
{
    $t = str_replace(['’', '`'], "'", ma_plat($texte));
    return ma_demande_doc_pieces($t) || ma_demande_schema_electrique($t)
        || (bool) preg_match("/\\b(notices?|mode d'emploi|manuels? d'utilisation|certificats?|declarations? (?:ce |ue )?(?:de )?conformite|conformite ce"
        . "|documents? (?:reglementaires?|techniques?|constructeur|de conformite)|documentation|fiches? techniques?|dossier technique"
        . "|proces[- ]verbal d'epreuve|pv d'epreuve)\\b/u", $t);
}

/** Documents de pièces : vue éclatée, nomenclature, notice / catalogue / liste / plan de pièces → équipe pièces. */
function ma_demande_doc_pieces(string $texte): bool
{
    $t = str_replace(['’', '`'], "'", ma_plat($texte));
    return (bool) preg_match("/\\b(vues? eclatees?|eclates? (?:des |de |du )?pieces?|nomenclatures?"
        . "|(?:notices?|catalogues?|listes?|liste|documentation|plans?|schemas?|dessins?)(?: des| de| du)? pieces?(?: detachees| de rechange)?)\\b/u", $t);
}

/** Schéma électrique (ou de câblage, plan électrique) d'une machine → boîte Devis acquisitions (Cyril, 05/11). */
function ma_demande_schema_electrique(string $texte): bool
{
    return (bool) preg_match('/\b(schemas? (electriques?|elec|de cablage|de branchement electrique)|plans? electriques?|cablage electrique)\b/u',
        str_replace(['’', '`'], "'", ma_plat($texte)));
}

/**
 * Documents envoyés par la boîte Devis acquisitions (Cyril, 10/11) : schéma électrique, notice d'utilisation,
 * notice de pièces. $explicite : le document doit être demandé (verbe de demande juste avant, document en tête
 * de l'objet, ou « svp » après) — sert au SAV, où « j'ai suivi la notice » n'est pas une demande de notice.
 */
function ma_demande_doc_acquisitions(string $texte, bool $explicite = false): bool
{
    $t = str_replace(['’', '`'], "'", ma_plat($texte));
    $schema = "schemas? (?:electriques?|elec|de cablage|de branchement electrique)|plans? electriques?|cablage electrique";
    $notice = "notices?|modes? d'emploi|manuels? (?:d'utilisation|d'instructions?|utilisateur|d'entretien)";
    $doc = "(?:$schema|$notice)";
    // Même bout de phrase : pas de ponctuation ni de « et / mais / il… » entre la demande et le document.
    $suite = "(?:(?!\\b(?:et|mais|car|puis|donc|il|elle|ils|elles|on)\\b)[^.!?\\n,;:])";
    $verbe = "envoy\\w*|renvoy\\w*|transmet\\w*|transmis|transferer|parvenir|fournir|recevoir|obtenir|besoin|cherch\\w*|recherch\\w*"
        . "|demand\\w*|souhait\\w*|voudr\\w*|aimer\\w*|pourri\\w*|pouvez|auri\\w*|avez|dispos\\w*|manqu\\w*|perdu\\w*|egare\\w*|recuper\\w*|telecharg\\w*";
    if (preg_match("/\\b(?:$verbe)\\b$suite{0,40}\\b$doc\\b|(?:^|«|objet ?:)\\s*(?:(?:re|tr|fw|fwd) ?: ?)*$doc\\b|\\b$doc\\b$suite{0,60}\\b(?:svp|s'il vous plait)\\b/u", $t)) {
        return true;
    }
    if ($explicite) {
        return false;
    }
    // Côté commerce : un schéma électrique cité suffit ; une notice aussi, sauf dans un devis ou une commande (« livré avec sa notice »).
    return (bool) preg_match("/\\b(?:$schema)\\b/u", $t)
        || (preg_match("/\\b(?:$notice)\\b/u", $t) && !preg_match('/\b(devis|prix|tarifs?|cotation|commande[rz]?)\b/u', $t));
}

/** Schéma ou notice demandés au SAV, hors urgence : c'est la boîte Devis acquisitions qui les envoie (Cyril, 10/11). */
function ma_rep_document_sav(array $d): bool
{
    if (ma_rep_service($d['service'] ?? null) !== 'sav' || ma_rep_urgent($d)) {
        return false;
    }
    return ma_demande_doc_acquisitions(implode(' ', [$d['type_panne'] ?? '', $d['besoin_commercial'] ?? '', $d['besoin_resume'] ?? '',
        $d['resume'] ?? '', $d['message_client'] ?? '']), true);
}

/** Nature d'une demande de documents : schéma ou notice (Devis acquisitions), pièces (vue éclatée, nomenclature…) ou équipement (certificat…). */
function ma_nature_documents(string $texte): ?string
{
    if (ma_demande_doc_acquisitions($texte)) {
        return 'schema_electrique';
    }
    return ma_demande_doc_pieces($texte) ? 'devis_pieces' : (ma_demande_documents($texte) ? 'commande_equipement' : null);
}

/**
 * Service d'une demande du chat : la catégorie donnée par Claire, sinon les mots de la demande.
 * Mots entiers seulement : « réglementaire » n'est pas « règlement », « savoir » n'est pas « SAV ».
 */
function ma_chat_service(array $l): string
{
    $cat = ma_plat($l['categorie'] ?? null);
    $parCat = ['sav' => 'SAV', 'technique' => 'SAV', 'finance' => 'FINANCE', 'compta' => 'FINANCE', 'comptabilite' => 'FINANCE',
        'equipement' => 'COMMERCIAL', 'pieces' => 'COMMERCIAL', 'commercial' => 'COMMERCIAL', 'commerce' => 'COMMERCIAL'];
    if (isset($parCat[$cat])) {
        return $parCat[$cat];
    }
    if (ma_est_rh($l)) {
        return 'RH';
    }
    $t = str_replace(['’', '`'], "'", ma_plat(($l['besoin_resume'] ?? '') . ' ' . ($l['statut'] ?? '')));
    if (ma_demande_documents($t)) {
        return 'COMMERCIAL';
    }
    foreach ([
        // Compta : factures, avoirs, paiements. « Avoir » seulement comme nom (« un avoir », « mon avoir », « demande d'avoir »).
        'FINANCE' => "/\\b(factur\\w*|reglements?|paiements?|compta\\w*|relances? de paiement|impayes?|virements?|echeancier"
            . "|(?:un|mon|son|notre|votre|leur|cet|l') ?avoir|avoirs|demandes? d'avoirs?)\\b/u",
        'SAV' => "/\\b(pannes?|en panne|fuites?|depann\\w*|interventions?|ne demarre|alarmes?|repar\\w*|probleme technique|entretien|maintenance|sav)\\b/u",
        'COMMERCIAL' => "/\\b(devis|prix|tarifs?|achats?|commandes?|pieces?|compresseurs?|secheurs?|documentation|livraisons?|colis)\\b/u",
    ] as $svc => $motif) {
        if (preg_match($motif, $t)) {
            return $svc;
        }
    }
    return 'AUTRE';
}

/**
 * Bloc de fin de conversation du chatbot (« Société : … », « Urgence : oui »…) : chaque ligne « Libellé : valeur »
 * devient un champ. Les libellés sont comparés sans accents ni majuscules.
 */
function ma_chat_lire_bloc(string $bloc): array
{
    $cles = ['societe' => 'societe', 'nom' => 'nom', 'prenom' => 'prenom', 'email' => 'email', 'telephone' => 'telephone',
        'departement' => 'departement', 'besoin resume' => 'besoin_resume', 'marque orientee' => 'marque_orientee',
        'type interlocuteur' => 'type_interlocuteur', 'statut' => 'statut', 'a verifier' => 'a_verifier', 'categorie' => 'categorie',
        'nature' => 'nature', 'reference' => 'reference', 'marque du materiel' => 'marque_materiel', 'modele' => 'modele',
        'n de serie' => 'numero_serie', 'numero de serie' => 'numero_serie', 'code postal du site' => 'code_postal',
        'urgence' => 'urgence', 'pourquoi urgent' => 'justification_urgence', 'demande existante' => 'demande_existante',
        'preference de contact' => 'preference_contact'];
    $out = [];
    foreach (preg_split('/\R/u', $bloc) ?: [] as $ligne) {
        if (!preg_match('/^\s*[-*]?\s*([^:]{2,40}?)\s*:\s*(.*)$/u', $ligne, $m)) {
            continue;
        }
        $k = trim(preg_replace('/[^a-z ]+/', ' ', ma_plat($m[1])));
        $k = preg_replace('/\s+/', ' ', $k);
        if (isset($cles[$k]) && trim($m[2], " \t`*") !== '') {
            $out[$cles[$k]] = trim($m[2], " \t`*");
        }
    }
    return $out;
}

/** Ce que le chat transmet, traduit en champs de demande. Les « non communiqué » sont écartés. */
function ma_chat_vers_demande(array $l): array
{
    $vide = fn($v) => in_array(ma_plat($v), ['', 'non communique', 'noncommunique', 'non renseigne', 'a qualifier', 'indetermine', 'inconnu', 'nc', 'n/a', '-',
        'non concerne', 'non', 'aucun', 'aucune'], true);
    $propre = fn($v) => $vide($v) ? null : trim((string) $v);
    $cat = ma_plat($l['categorie'] ?? null);
    $interloc = ma_plat($l['type_interlocuteur'] ?? null);
    $dep = strtoupper(trim((string) ($l['departement'] ?? '')));
    $cp = preg_match('/\b(\d{5})\b/', (string) ($l['code_postal'] ?? ''), $m) ? $m[1] : null;
    $nature = ma_plat($l['nature'] ?? null);
    $natures = ['devis_equipement', 'commande_equipement', 'devis_pieces', 'commande_pieces', 'autre'];
    $ref = $propre($l['reference'] ?? null);
    $svc = ma_chat_service($l);
    // Nature dite par Claire, sinon demande de documents (pièces : vue éclatée… ; équipement : notice,
    // certificat…), sinon déduite de la catégorie.
    $docs = $svc === 'COMMERCIAL' ? ma_nature_documents((string) ($l['besoin_resume'] ?? '')) : null;
    $nature = in_array($nature, $natures, true) && $nature !== 'autre' ? $nature
        : ($docs ?? (['equipement' => 'devis_equipement', 'pieces' => 'devis_pieces'][$cat] ?? (in_array($nature, $natures, true) ? $nature : null)));
    // Marque : celle de la machine concernée (SAV, pièces), sinon la marque vers laquelle le chat oriente.
    $marque = $propre($l['marque_materiel'] ?? null) ?? $propre($l['marque_orientee'] ?? ($l['marque'] ?? null));
    $besoin = $propre($l['besoin_resume'] ?? null);
    $infos = array_filter([
        $besoin,
        $ref && $svc !== 'FINANCE' ? 'Référence : ' . $ref : null,
        ($p = $propre($l['type_interlocuteur'] ?? null)) ? 'Profil : ' . $p : null,
        ($p = $propre($l['marque_orientee'] ?? null)) && $p !== $marque ? 'Marque suggérée : ' . $p : null,
        in_array(ma_plat($l['statut'] ?? ''), ['expert n2'], true) ? 'Demande technique pointue (expert)' : null,
        ($p = $propre($l['a_verifier'] ?? null)) ? 'Coordonnées à vérifier : ' . $p : null,
        ($p = $propre($l['preference_contact'] ?? null)) ? 'Préfère être contacté ' . (['email' => 'par e-mail', 'e mail' => 'par e-mail', 'telephone' => 'par téléphone',
            'les deux' => 'par e-mail ou par téléphone'][ma_plat($p)] ?? 'par ' . $p) : null,
        ($p = $propre($l['page_title'] ?? null) ?? $propre($l['page_url'] ?? null)) ? 'Page : ' . $p : null,
    ]);
    $existante = trim((string) ($l['demande_existante'] ?? ''));
    return [
        'service' => $svc,
        'canal' => 'chat',
        'source' => 'chatbot',
        'date' => $l['date'] ?? null,
        'societe' => $propre($l['societe'] ?? null),
        'contact' => trim(implode(' ', array_filter([$propre($l['prenom'] ?? null), $propre($l['nom'] ?? null)]))) ?: null,
        'telephone' => $propre($l['telephone'] ?? null),
        'email' => str_contains((string) ($l['email'] ?? ''), '@') ? trim((string) $l['email']) : null,
        'marque' => $marque,
        'modele' => $propre($l['modele'] ?? null),
        'numero_serie' => $propre($l['numero_serie'] ?? null),
        'departement' => $cp ? ma_departement($cp) : (preg_match('/^(\d{2,3}|2A|2B)$/', $dep) ? $dep : null),
        'code_postal' => $cp,
        'type_interlocuteur' => str_contains($interloc, 'distri') ? 'distributeur' : (str_contains($interloc, 'final') || str_contains($interloc, 'utilisateur') ? 'utilisateur_final'
            : (str_contains($interloc, 'install') ? 'installateur' : (str_contains($interloc, 'particulier') ? 'particulier' : null))),
        'nature' => $svc === 'COMMERCIAL' ? $nature : null,
        'besoin_commercial' => $svc === 'COMMERCIAL' ? $besoin : null,
        'type_panne' => $svc === 'SAV' ? $besoin : null,
        'reference_facture' => $svc === 'FINANCE' ? $ref : null,
        'resume' => implode(' | ', $infos) ?: null,
        'urgence' => $svc === 'SAV' && ma_bool($l['urgence'] ?? false),
        'justification_urgence' => $propre($l['justification_urgence'] ?? null),
        'relance_demande_id' => preg_match('/(\d+)/', $existante, $m) ? (int) $m[1] : null,
        'demande_existante' => $existante !== '' && !$vide($existante),
    ];
}

/**
 * Le lead du chat devient une demande (ou met à jour la sienne, si le visiteur complète sa demande dans
 * l'heure). Même routage que le répondeur. Le client n'est prévenu par la plateforme que lorsque le
 * paramètre chat_notifier_client vaut 1 : tant que le scénario du chatbot envoie son propre e-mail au
 * visiteur, on évite le doublon.
 */
function ma_chat_demande(PDO $db, int $leadId): ?array
{
    $st = $db->prepare('SELECT * FROM chat_leads WHERE id = ?');
    $st->execute([$leadId]);
    $l = $st->fetch();
    if (!$l) {
        return null;
    }
    $d = ma_chat_vers_demande($l);
    if (!empty($l['demande_id'])) {
        $st = $db->prepare('SELECT * FROM rep_demandes WHERE id = ?');
        $st->execute([(int) $l['demande_id']]);
        if ($dem = $st->fetch()) {
            $maj = [];
            foreach (['societe', 'contact', 'email', 'marque', 'modele', 'numero_serie', 'code_postal', 'departement', 'nature', 'resume',
                'besoin_commercial', 'type_panne', 'reference_facture', 'justification_urgence'] as $c) {
                if (($d[$c] ?? null) !== null && (string) $d[$c] !== (string) $dem[$c]) {
                    $maj[$c] = $d[$c];
                }
            }
            $tel = ma_tel((string) ($d['telephone'] ?? ''));
            if ($tel && preg_match('/^\d{9,15}$/', $tel) && $tel !== $dem['tel']) {
                $maj['tel'] = $tel;
            }
            // Urgence précisée après coup : la demande SAV passe en URGENT (et l'équipe reçoit le SMS).
            $devientUrgente = $dem['service'] === 'SAV' && !empty($d['urgence']) && $dem['priorite'] !== 'URGENT';
            if ($devientUrgente) {
                $maj['priorite'] = 'URGENT';
            }
            if ($maj) {
                $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($maj)));
                $db->prepare("UPDATE rep_demandes SET $sets WHERE id = ?")->execute([...array_values($maj), $dem['id']]);
                ma_rep_evenement($db, (int) $dem['id'], 'modifiee', 'Claire', 'chat', 'Le visiteur a complété sa demande sur le chat : ' . implode(', ', array_keys($maj)), $maj);
                ma_client_rattacher($db, (int) $dem['id']);
            }
            $rt = ma_rep_router($db, array_merge($dem, $maj, ['jeton_interne' => $dem['jeton_interne']]));
            $st->execute([(int) $dem['id']]);
            $dem = $st->fetch();
            return ['id' => (int) $dem['id'], 'demande' => $dem, 'rt' => $rt, 'liens' => ma_rep_liens($db, $dem), 'nouvelle' => false,
                'devient_urgente' => $devientUrgente];
        }
    }
    // « Je vous ai déjà contactés pour ça » sans numéro : sa dernière demande du même service (60 jours).
    if (empty($d['relance_demande_id']) && !empty($d['demande_existante'])) {
        $tel = ma_tel_cle($d['telephone'] ?? null);
        $email = $d['email'] ? mb_strtolower($d['email']) : null;
        if ($tel || $email) {
            $q = $db->prepare("SELECT id FROM rep_demandes WHERE service = ? AND created_at >= ? AND ((? IS NOT NULL AND tel = ?) OR (? IS NOT NULL AND lower(email) = ?))
                ORDER BY created_at DESC LIMIT 1");
            $q->execute([$d['service'], date('Y-m-d H:i:s', time() - 60 * 86400), $tel, $tel, $email, $email]);
            $d['relance_demande_id'] = (int) $q->fetchColumn() ?: null;
        }
    }
    $r = ma_rep_creer_demande($db, $d, ['notifier' => ma_param($db, 'chat_notifier_client') === '1']);
    $db->prepare('UPDATE chat_leads SET demande_id = ? WHERE id = ?')->execute([$r['id'], $leadId]);
    return $r + ['nouvelle' => true];
}

/** Reprise, une seule fois, des leads du chat enregistrés avant le circuit commun. Rien n'est envoyé. */
function ma_chat_reprise(PDO $db): int
{
    $n = 0;
    foreach ($db->query('SELECT * FROM chat_leads WHERE demande_id IS NULL ORDER BY date, id')->fetchAll() as $l) {
        $suivi = ma_plat($l['suivi'] ?? 'nouveau');
        $quand = $l['updated_at'] ?: $l['date'];
        $opt = ['reprise' => 'Reprise du chatbot'];
        if ($suivi === 'contacte') {
            $opt += ['statut' => 'en_cours', 'pris_at' => $quand];
        } elseif (in_array($suivi, ['converti', 'perdu'], true)) {
            $opt += ['statut' => 'traite', 'traite_at' => $quand, 'traite_par' => $suivi === 'converti' ? 'Converti (chatbot)' : 'Perdu (chatbot)'];
        }
        $d = ma_chat_vers_demande($l);
        if (trim((string) ($l['commentaire'] ?? '')) !== '') {
            $d['commentaire'] = trim((string) $l['commentaire']);
        }
        $r = ma_rep_creer_demande($db, $d, $opt);
        $db->prepare('UPDATE chat_leads SET demande_id = ? WHERE id = ?')->execute([$r['id'], $l['id']]);
        $n++;
    }
    return $n;
}

// ------------------------------------------------------------------ Boîte service clients : chaque e-mail est une demande
// Claire ADV répond toujours aux demandes de prix d'équipements et de maintenance. En plus, chaque e-mail
// reçu devient une demande numérotée, routée comme un appel ou un chat (SAV au SAV, compta à la compta…),
// avec le suivi par lien pour le client.

/**
 * Le message du client, sans l'historique cité en dessous (« Le … a écrit », « De : », « From: »…).
 * E-mail transféré (« Fwd: », « TR: ») ou entièrement cité (« > ») : le message utile est le message transféré.
 */
function ma_email_corps(?string $txt, ?string $sujet = null): string
{
    $t = str_replace("\r", '', (string) $txt);
    $corps = ma_email_coupe($t);
    if (!preg_match('/\p{L}{3,}/u', $corps)) {
        $corps = '';
    }
    $transfert = preg_match('/^\s*>?\s*(?:-{3,}\s*(?:Forwarded message|Message transf)|D[ée]but du message (?:r[ée]exp[ée]di[ée]|transf[ée]r[ée]))/miu', $t)
        || preg_match('/^\s*((re|aw)\s*:\s*)*(fwd?|tr)\s*:/iu', (string) $sujet);
    // Réponse vide à l'un de nos e-mails (« RE: », pièce jointe seule) : le texte cité est le nôtre, pas le sien.
    $reponse = preg_match('/^\s*(re|aw|r[ée]p)\s*:/iu', (string) $sujet);
    if (($corps === '' && !$reponse) || $transfert) {
        $suite = ma_email_transfere($t);
        if (preg_match('/\p{L}{3,}/u', $suite) && $suite !== $corps) {
            return $corps === '' ? $suite : $corps . "\n\n— Message transféré —\n" . $suite;
        }
    }
    return $corps;
}

/** Ce qui précède la première citation ou le premier en-tête de message (« > », « De : », « ---- Forwarded… »). */
function ma_email_coupe(string $t): string
{
    $coupe = preg_split('/^\s*(?:>|Le .{4,120}a écrit\s*:|On .{4,120}wrote\s*:|De\s*:|From\s*:|Envoyé\s*:|-{3,}\s*(?:Original|Message d|Forwarded|Message transf)|_{8,}|D[ée]but du message)/miu', $t, 2);
    $t = trim($coupe[0] ?? $t);
    return trim(preg_replace("/\n{3,}/", "\n\n", $t));
}

/** Le message transféré ou cité : sans les « > », sans son en-tête (De, Date, Objet, À…), sans l'historique plus ancien. */
function ma_email_transfere(string $t): string
{
    if (preg_match('/^\s*(?:>|-{3,}\s*(?:Forwarded|Message transf|Original|Message d)|_{8,}|D[ée]but du message|De\s*:|From\s*:)/miu', $t, $m, PREG_OFFSET_CAPTURE)) {
        $t = substr($t, $m[0][1]);
    }
    // Un niveau de citation en moins.
    $t = ltrim(implode("\n", array_map(fn($l) => preg_replace('/^\s*>\s?/', '', $l), explode("\n", $t))));
    // Marqueur de transfert, puis en-tête du message transféré.
    $t = preg_replace('/^(?:-{3,}[^\n]*|_{8,}\s*|D[ée]but du message[^\n]*)\n/iu', '', $t);
    $t = preg_replace('/^(?:[ \t]*(?:De|From|Envoy[ée]|Sent|Date|[ÀA]|To|Cc|Objet|Subject)[ \t]*:[^\n]*\n)+/iu', '', ltrim($t));
    return ma_email_coupe($t);
}

/** Un e-mail tel qu'on le lit : sans les « > » quand tout est cité, sans les liens de signature, lignes vides resserrées. */
function ma_email_lisible(?string $txt): string
{
    $t = str_replace("\r", '', (string) $txt);
    $lignes = explode("\n", $t);
    $pleines = array_filter($lignes, fn($x) => trim($x) !== '');
    $citees = array_filter($pleines, fn($x) => (bool) preg_match('/^\s*>/', $x));
    if ($pleines && count($citees) >= 0.8 * count($pleines)) {
        $t = implode("\n", array_map(fn($x) => preg_replace('/^\s*>\s?/', '', $x), $lignes));
    }
    $t = preg_replace('/<\s*(?:https?:\/\/|mailto:)[^>]*>/i', '', $t);
    $t = preg_replace('/\[\s*(?:https?:\/\/|mailto:)[^\]]*\]/i', '', $t);
    $t = preg_replace("/[ \t]+\n/", "\n", $t);
    $t = trim(preg_replace("/\n{3,}/", "\n\n", $t));
    return mb_strlen($t) > 20000 ? mb_substr($t, 0, 20000) . "\n…" : $t;
}

/** Les e-mails du client rattachés à une demande (journal de Claire ADV) : texte complet lisible et réponse de Claire. */
function ma_demande_emails(PDO $db, int $demandeId): array
{
    $st = $db->prepare('SELECT * FROM adv_demandes WHERE demande_id = ? ORDER BY date, id');
    $st->execute([$demandeId]);
    $out = [];
    foreach ($st->fetchAll() as $a) {
        $nom = ma_email_nom($a['from_nom'] ?? null);
        $rep = trim((string) ($a['mail_envoye'] ?? ''));
        $ecarte = str_starts_with((string) ($a['commentaire'] ?? ''), 'Démarchage') || str_starts_with((string) ($a['commentaire'] ?? ''), 'Avis de non-remise')
            || str_starts_with((string) ($a['commentaire'] ?? ''), 'Réponse du client à l');
        $out[] = ['id' => (int) $a['id'], 'date' => $a['date'], 'sujet' => $a['sujet'],
            'de' => $nom ? $nom . ' <' . $a['from_email'] . '>' : (string) $a['from_email'],
            'texte' => ma_email_lisible($a['message'] ?? ''), 'pieces_jointes' => $a['pieces_jointes'] ?? null,
            'reponse' => $rep !== '' && !$ecarte && ($a['tag'] ?? '') !== 'RECU' ? $rep : null,
            'reponse_etat' => !empty($a['envoye_at']) ? 'envoyée au client ' . ma_date_fr($a['envoye_at'])
                : (($a['statut_suivi'] ?? '') === 'a_valider' ? 'proposée, pas encore envoyée (à valider dans Claire ADV › E-mails)' : 'pas envoyée au client')];
    }
    return $out;
}

/**
 * Démarchage d'un fournisseur (consultant, agence, logiciel, prestataire) : ce n'est pas une demande client.
 * Il part seulement au responsable des sujets indéterminés (Cyril), sans SMS, sans accusé ni réponse de Claire.
 * Une formule de fin de démarchage suffit ; sinon il faut au moins deux tournures de prestataire différentes.
 */
function ma_demarchage(string $sujet, string $corps): bool
{
    $t = str_replace(['’', '`'], "'", ma_plat($sujet . ' ' . $corps));
    if (preg_match("/je n'insisterai pas|si (ce|le) sujet n'est pas (pertinent|prioritaire)|si (je ne suis pas|vous n'etes pas) (le bon|la bonne) interlocut"
        . "|(rediriger|orienter) vers la (bonne )?personne (en charge|concernee)|(pour|vous) (vous )?desinscrire|se desinscrire|desabonnement|unsubscribe"
        . "|ne plus recevoir (nos|mes|ces) (e-?mails|messages)/u", $t)) {
        return true;
    }
    preg_match_all("/\b(je (realise|vous propose|propose mes services|developpe des|accompagne les)|nous (proposons|accompagnons|aidons) (les|des) (entreprises|pme|societes|industriels|distributeurs)"
        . "|notre (agence|cabinet|solution|plateforme|offre de services)|mission (courte|de \d)|(cadree? )?au forfait|cas d'usage|tableaux? de bord (excel|power)|power (query|bi)"
        . "|generation de (leads|prospects)|seo|visibilite (en ligne|sur internet)|(echange|appel|rendez-vous|visio) de (10|15|20|30) ?min|demonstration gratuite|audit gratuit"
        . "|partenariat commercial|(augmenter|booster) (votre|vos) (chiffre|ventes|visibilite))\b/u", $t, $m);
    return count(array_unique($m[0])) >= 2;
}

/** Service d'un e-mail : recrutement, panne, compta, sinon commerce si c'est une demande de prix ou de matériel. */
function ma_email_service(string $sujet, string $corps, ?string $famille): string
{
    if (ma_est_rh(['resume' => $sujet . ' ' . $corps])) {
        return 'RH';
    }
    if (ma_demarchage($sujet, $corps)) {
        return 'AUTRE';
    }
    $sav = '/\b(pannes?|en panne|depann\w*|fuites?|alarmes?|interventions?|repar\w*|ne (?:demarre|fonctionne|marche) (?:plus|pas)|code (?:d.)?erreur'
        . '|a l.arret|arret de (?:la )?production|production (?:arretee|bloquee)|bruit anormal|surchauffe|disjonct\w*|sav)\b/u';
    // « échéance » seule désigne souvent une échéance d'entretien (« nombre d'heures ni l'échéance ») :
    // elle ne compte comme mot de compta que suivie de paiement, règlement ou facture.
    $fin = '/\b(factur\w*|reglements?|paiements?|virement|releve de compte|impayes?|echeancier|echeances? (?:de|du|des) (?:paiement|reglement|facture)s?|lettrage)\b/u';
    $s = ma_plat($sujet);
    $t = ma_plat($sujet . ' ' . $corps);
    // L'objet tranche d'abord ; dans le corps, une panne passe avant une question de facture.
    foreach ([[$s, true], [$t, false]] as [$texte]) {
        if (preg_match($sav, $texte)) {
            return 'SAV';
        }
        if (preg_match($fin, $texte)) {
            return 'FINANCE';
        }
    }
    if (in_array(ma_plat($famille), ['equipements', 'maintenance'], true) || ma_demande_documents($t)
        || preg_match('/\b(devis|prix|tarifs?|cotation|commande|pieces?|kit|compresseurs?|secheurs?|filtres?)\b/u', $t)) {
        return 'COMMERCIAL';
    }
    return 'AUTRE';
}

/** Ce qu'on peut tirer d'un e-mail : téléphone, code postal du site, urgence, marque, société. */
function ma_email_infos(PDO $db, string $sujet, string $corps, string $from): array
{
    $standard = ma_tel_cle(ma_param($db, 'rep_standard_tel', '01 34 32 95 00'));
    $tel = null;
    if (preg_match_all('/(?:\+33\s?\(?0?\)?\s?|0033\s?|\b0)[1-9](?:[\s.\-]?\d{2}){4}\b/u', $corps, $m)) {
        foreach ($m[0] as $x) {
            $k = ma_tel_cle($x);
            if ($k && $k !== $standard) {
                $tel = $x;
                break;
            }
        }
    }
    $internes = array_filter(array_map('trim', explode(',', ma_param($db, 'cp_internes', '95150,95740'))));
    $cp = null;
    if (preg_match_all('/\b((?:0[1-9]|[1-8]\d|9[0-8])\d{3})\s+(?:cedex\s+)?[A-ZÉÈ][\p{L}\'\- ]{2,}/u', $corps, $m)) {
        foreach ($m[1] as $x) {
            if (!in_array($x, $internes, true)) {
                $cp = $x;
                break;
            }
        }
    }
    $t = ma_plat($sujet . ' ' . $corps);
    $urgent = (bool) preg_match('/\b(urgent\w*|urgence|a l.arret|arret de (?:la )?production|production (?:arretee|bloquee)|plus d.air)\b/u', $t);
    $marque = null;
    foreach (['worthington' => 'Worthington Creyssensac', 'creyssensac' => 'Worthington Creyssensac', 'pneumatech' => 'Pneumatech',
        'abac' => 'ABAC', 'mauguiere' => 'Mauguière', 'sprx' => 'SPRX (Worthington Creyssensac / Mauguière)'] as $mot => $nom) {
        if (preg_match('/\b' . $mot . '\b/u', $t)) {
            $marque = $nom;
            break;
        }
    }
    // Société devinée depuis le domaine de l'adresse, sauf messageries grand public.
    $societe = null;
    $dom = strtolower((string) substr(strrchr($from, '@') ?: '', 1));
    $publics = ['gmail', 'hotmail', 'outlook', 'live', 'yahoo', 'orange', 'wanadoo', 'free', 'sfr', 'laposte', 'icloud', 'me', 'aol', 'gmx', 'bbox', 'neuf', 'msn', 'protonmail'];
    if ($dom !== '') {
        $base = explode('.', $dom)[0];
        if (!in_array($base, $publics, true)) {
            $societe = mb_convert_case(str_replace(['-', '_'], ' ', $base), MB_CASE_TITLE);
        }
    }
    return ['tel' => $tel, 'code_postal' => $cp, 'urgent' => $urgent, 'marque' => $marque, 'societe' => $societe];
}

/** « MACHADO, REMY » → « Remy Machado » ; le reste tel quel. */
function ma_email_nom(?string $nom): ?string
{
    $n = trim((string) $nom, " \t\"'");
    if ($n === '') {
        return null;
    }
    if (preg_match('/^([^,]+),\s*(.+)$/u', $n, $m)) {
        $n = $m[2] . ' ' . $m[1];
    }
    return mb_strtoupper($n) === $n ? mb_convert_case(mb_strtolower($n), MB_CASE_TITLE) : $n;
}

/**
 * Crée (une seule fois) la demande d'un e-mail journalisé dans adv_demandes et prévient l'équipe.
 * Options : equipe_par_make (le scénario Make envoie lui-même le mail à l'équipe, avec les pièces
 * jointes) ; ticket_dans_reponse (le n° figure déjà dans la réponse de Claire : pas d'accusé de réception en plus).
 */
function ma_email_demande(PDO $db, int $advId, array $opt = []): ?array
{
    $st = $db->prepare('SELECT * FROM adv_demandes WHERE id = ?');
    $st->execute([$advId]);
    $a = $st->fetch();
    if (!$a) {
        return null;
    }
    if (!empty($a['demande_id'])) {
        $q = $db->prepare('SELECT * FROM rep_demandes WHERE id = ?');
        $q->execute([(int) $a['demande_id']]);
        if ($dem = $q->fetch()) {
            return ['id' => (int) $dem['id'], 'demande' => $dem, 'liens' => ma_rep_liens($db, $dem), 'nouvelle' => false];
        }
    }
    $from = trim((string) $a['from_email']);
    // E-mails écartés par les filtres du scénario (RECU), sans expéditeur, ou venant de chez nous : pas de demande.
    if (($a['tag'] === 'RECU' && empty($opt['forcer'])) || !str_contains($from, '@') || ma_est_interne($from, ma_domaines_internes($db))) {
        return null;
    }
    // Avis de non-remise ou réponse automatique : pas de demande, même à la main.
    if (ma_email_rebond($from, $a['sujet'] ?? null, $a['from_nom'] ?? null)) {
        return null;
    }
    $d = ma_email_vers_demande($db, $a);
    $svc = $d['service'];
    $notifier = $opt['notifier_client'] ?? (!($a['tag'] === 'AUTO' && !empty($opt['ticket_dans_reponse'])) && empty($d['demarchage']));
    $r = ma_rep_creer_demande($db, $d, ['notifier' => (bool) $notifier]);
    $db->prepare('UPDATE adv_demandes SET demande_id = ? WHERE id = ?')->execute([$r['id'], $advId]);
    if (empty($opt['equipe_par_make'])) {
        $rt = $r['rt'];
        $dest = array_values(ma_liste_emails(str_replace(';', ',', $rt['to'] . ',' . $rt['cc'])));
        $envoi = $dest ? ma_webhook_suivi($db, ['evenement' => 'transfert', 'demande_id' => (int) $r['id'], 'mobile' => false, 'tel' => '',
            'email' => implode(',', $dest), 'objet' => $rt['objet'], 'html' => $rt['mail_html'], 'texte' => '', 'lien' => $r['liens']['interne'] ?? '',
            'sms' => $svc === 'SAV' ? $rt['sms'] : '', 'sms_texte' => $rt['sms_texte']]) : 'aucune adresse';
        $db->prepare('INSERT INTO executions_log(scenario, date, statut, type_evenement, resume) VALUES (?,?,?,?,?)')
            ->execute(['adv', ma_now(), str_starts_with($envoi, 'échec') ? 'erreur' : 'ok', 'demande_email',
                'E-mail ' . $advId . ' → demande n° ' . $r['id'] . ' (' . $svc . ') : équipe prévenue — ' . $envoi]);
    }
    return $r + ['nouvelle' => empty($r['relance'])];
}

/** Ce que la demande d'un e-mail contiendra (sans rien enregistrer) : sert aussi à l'aperçu du routage. */
function ma_email_vers_demande(PDO $db, array $a): array
{
    $from = trim((string) $a['from_email']);
    $sujet = trim((string) $a['sujet']);
    $corps = ma_email_corps($a['message'], $sujet);
    $svc = ma_email_service($sujet, $corps, $a['famille']);
    $info = ma_email_infos($db, $sujet, $corps, $from);
    $extrait = mb_strlen($corps) > 600 ? mb_substr($corps, 0, 597) . '…' : $corps;
    $claire = array_filter([$a['techno'] ? 'Techno : ' . $a['techno'] : null, $a['critere'] ? 'Critère : ' . $a['critere'] : null,
        $a['pression'] ? 'Pression : ' . $a['pression'] : null, $a['configuration'] ? 'Configuration : ' . $a['configuration'] : null]);
    $pj = trim((string) ($a['pieces_jointes'] ?? ''));
    $demarchage = ma_demarchage($sujet, $corps);
    $resume = implode(' | ', array_filter([
        $demarchage ? 'Démarchage commercial d\'un fournisseur : transmis à vous seul, pas de réponse au démarcheur' : null,
        'E-mail « ' . ($sujet ?: 'sans objet') . ' »',
        $svc === 'COMMERCIAL' && $a['tag'] === 'AUTO' ? 'Claire ADV a répondu au client avec une proposition' : null,
        $svc === 'COMMERCIAL' && $a['tag'] === 'ESCALADE' ? 'Réponse de Claire ADV à valider (onglet E-mails)' : null,
        $claire ? implode(', ', $claire) : null,
        $pj !== '' ? 'Pièces jointes : ' . $pj . ' (dans la boîte service clients)' : null,
    ]));
    $d = [
        'service' => $svc, 'canal' => 'email', 'source' => 'email', 'date' => $a['date'],
        'societe' => $info['societe'], 'contact' => ma_email_nom($a['from_nom']), 'email' => $from, 'telephone' => $info['tel'],
        'marque' => $info['marque'], 'code_postal' => $info['code_postal'],
        'departement' => $info['code_postal'] ? ma_departement($info['code_postal']) : null,
        'nature' => $svc === 'COMMERCIAL' ? (ma_nature_documents($sujet . ' ' . $corps) ?? (ma_plat($a['famille']) === 'maintenance'
            || preg_match('/\b(pieces?|filtres?|kits?|clapets?|soupapes?|cartouches?|courroies?|separateurs?|valves?|vannes?|electrovannes?|huile|entretien|revision|maintenance)\b/u', ma_plat($sujet . ' ' . $corps))
            ? 'devis_pieces' : 'devis_equipement')) : null,
        'besoin_commercial' => $svc === 'COMMERCIAL' || $demarchage ? $extrait : null,
        'type_panne' => $svc === 'SAV' ? $extrait : null,
        'resume' => $resume,
        // Texte du client (sans la citation) : sert quand il répond à un e-mail de l'équipe.
        'message_client' => $extrait,
        'demarchage' => $demarchage,
        'urgence' => $svc === 'SAV' && $info['urgent'],
        'justification_urgence' => $svc === 'SAV' && $info['urgent'] ? 'Signalé urgent dans l\'e-mail : « ' . ($sujet ?: mb_substr($corps, 0, 80)) . ' »' : null,
    ];
    // Réponse à un de nos e-mails de suivi (« demande n° 85 ») : c'est une relance, pas une nouvelle demande.
    if (preg_match('/demande\s+n\W{0,2}\s*(\d{1,7})\b/iu', $sujet . ' ' . $corps, $m)) {
        $d['relance_demande_id'] = (int) $m[1];
    }
    return $d;
}

// ------------------------------------------------------------------ Pièces jointes des demandes
// Ce que le client a envoyé (photo, vidéo, PDF) est gardé avec la demande : rien ne reste seulement
// dans une boîte e-mail. Fichiers dans data/pieces/ (fermé au web), servis après contrôle d'accès.

const MA_PIECES_TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
    'heic' => 'image/heic', 'heif' => 'image/heif', 'pdf' => 'application/pdf', 'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime',
    'webm' => 'video/webm', '3gp' => 'video/3gpp', 'avi' => 'video/x-msvideo', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'wav' => 'audio/wav',
    'ogg' => 'audio/ogg', 'opus' => 'audio/ogg', 'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'csv' => 'text/csv',
    'txt' => 'text/plain', 'zip' => 'application/zip', 'eml' => 'message/rfc822', 'msg' => 'application/vnd.ms-outlook'];
/** Types affichés dans le navigateur ; tout le reste est proposé au téléchargement. */
const MA_PIECES_EN_LIGNE = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf', 'video/mp4', 'video/quicktime',
    'video/webm', 'audio/mpeg', 'audio/mp4', 'audio/wav', 'audio/ogg'];

function ma_pieces_dossier(): string
{
    $d = __DIR__ . '/data/pieces';
    if (!is_dir($d)) {
        @mkdir($d, 0755, true);
    }
    return $d;
}

/** Nom affichable et sans danger (pas de chemin, pas de caractères de contrôle). */
function ma_piece_nom(string $nom): string
{
    $nom = basename(str_replace('\\', '/', $nom));
    $nom = trim(preg_replace('/[\x00-\x1F\x7F"<>|]+/u', '', $nom));
    return mb_substr($nom !== '' ? $nom : 'piece-jointe', 0, 150);
}

/**
 * Enregistre une pièce jointe pour une demande. $source : chemin d'un fichier reçu (upload) ou contenu brut.
 * Rend la ligne enregistrée. Un fichier refusé (trop lourd, vide) est noté avec l'erreur, pour que
 * l'équipe sache qu'il existe et aille le chercher dans l'e-mail d'origine.
 */
function ma_piece_ajouter(PDO $db, int $demandeId, string $nom, ?string $chemin, ?string $contenu, string $source = 'equipe', ?string $par = null, ?int $advId = null, ?string $erreur = null, bool $evenement = true): array
{
    $nom = ma_piece_nom($nom);
    $ext = strtolower(pathinfo($nom, PATHINFO_EXTENSION));
    $taille = $chemin !== null && is_file($chemin) ? (int) filesize($chemin) : ($contenu !== null ? strlen($contenu) : 0);
    $max = (int) (ma_param($db, 'pieces_max_mo', '250') ?: 250) * 1048576;
    if ($erreur === null && $taille === 0) {
        $erreur = 'fichier vide ou non reçu';
    }
    if ($erreur === null && $taille > $max) {
        $erreur = 'trop lourd (' . round($taille / 1048576) . ' Mo, limite ' . round($max / 1048576) . ' Mo)';
    }
    $type = MA_PIECES_TYPES[$ext] ?? 'application/octet-stream';
    $fichier = null;
    if ($erreur === null) {
        $fichier = bin2hex(random_bytes(16));
        $dest = ma_pieces_dossier() . '/' . $fichier;
        $ok = $chemin !== null ? (is_uploaded_file($chemin) ? move_uploaded_file($chemin, $dest) : copy($chemin, $dest)) : file_put_contents($dest, $contenu) !== false;
        if (!$ok) {
            $fichier = null;
            $erreur = 'enregistrement impossible sur le serveur';
        }
    }
    $id = ma_inserer($db, 'rep_pieces', ['demande_id' => $demandeId, 'adv_id' => $advId, 'nom' => $nom, 'type' => $type, 'taille' => $taille,
        'fichier' => $fichier, 'source' => $source, 'ajoute_par' => $par, 'erreur' => $erreur, 'created_at' => ma_now()]);
    $poids = $taille >= 1048576 ? round($taille / 1048576, 1) . ' Mo' : max(1, (int) round($taille / 1024)) . ' Ko';
    $evenement && ma_rep_evenement($db, $demandeId, 'piece', $par ?: ($source === 'email' ? 'Client' : null), $source === 'email' ? 'email' : 'plateforme',
        $erreur === null ? 'Pièce jointe : ' . $nom . ' (' . $poids . ')' : 'Pièce jointe non enregistrée : ' . $nom . ' — ' . $erreur,
        ['piece_id' => $id, 'nom' => $nom, 'taille' => $taille]);
    $st = $db->prepare('SELECT * FROM rep_pieces WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch();
}

/** Retire des pièces (fichier et ligne) : images d'une réponse qui n'est finalement pas partie. */
function ma_rep_pieces_retirer(PDO $db, array $ids): void
{
    foreach ($ids as $pid) {
        $st = $db->prepare('SELECT fichier FROM rep_pieces WHERE id = ?');
        $st->execute([(int) $pid]);
        $f = (string) $st->fetchColumn();
        if ($f !== '') {
            @unlink(ma_pieces_dossier() . '/' . basename($f));
        }
        $db->prepare('DELETE FROM rep_pieces WHERE id = ?')->execute([(int) $pid]);
    }
}

/** Pièces d'une demande, pour l'affichage (sans le nom de fichier interne). */
function ma_pieces_liste(PDO $db, int $demandeId): array
{
    $st = $db->prepare('SELECT id, demande_id, nom, type, taille, source, ajoute_par, erreur, created_at, envoye_client_at FROM rep_pieces WHERE demande_id = ? ORDER BY id');
    $st->execute([$demandeId]);
    return array_map(fn($p) => $p + ['en_ligne' => in_array($p['type'], MA_PIECES_EN_LIGNE, true)], $st->fetchAll());
}

/** Envoie le fichier au navigateur (lecture partielle gérée : les vidéos se lisent aussi sur iPhone). */
function ma_piece_servir(array $p, bool $telecharger = false): never
{
    $chemin = ma_pieces_dossier() . '/' . basename((string) $p['fichier']);
    if (empty($p['fichier']) || !is_file($chemin)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Pièce jointe introuvable.';
        exit;
    }
    $taille = (int) filesize($chemin);
    $enLigne = !$telecharger && in_array($p['type'], MA_PIECES_EN_LIGNE, true);
    $nomAscii = preg_replace('/[^A-Za-z0-9._ -]/', '_', (string) $p['nom']);
    header_remove('Content-Type');
    header('Content-Type: ' . ($enLigne ? $p['type'] : 'application/octet-stream'));
    header('Content-Disposition: ' . ($enLigne ? 'inline' : 'attachment') . '; filename="' . $nomAscii . '"; filename*=UTF-8\'\'' . rawurlencode((string) $p['nom']));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox");
    header('Cache-Control: private, max-age=3600');
    header('Accept-Ranges: bytes');
    $debut = 0;
    $fin = $taille - 1;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string) $_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] === '' && $m[2] !== '') {
            $debut = max(0, $taille - (int) $m[2]);
        } else {
            $debut = (int) $m[1];
            if ($m[2] !== '') {
                $fin = min($fin, (int) $m[2]);
            }
        }
        if ($debut > $fin || $debut >= $taille) {
            http_response_code(416);
            header('Content-Range: bytes */' . $taille);
            exit;
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $debut . '-' . $fin . '/' . $taille);
    }
    header('Content-Length: ' . ($fin - $debut + 1));
    $f = fopen($chemin, 'rb');
    fseek($f, $debut);
    $reste = $fin - $debut + 1;
    while ($reste > 0 && !feof($f)) {
        $bloc = fread($f, (int) min(1048576, $reste));
        echo $bloc;
        $reste -= strlen($bloc);
        flush();
    }
    fclose($f);
    exit;
}

/** Fichiers envoyés dans un formulaire (champ « fichier » ou « fichier[] ») → liste [nom, chemin, erreur]. */
function ma_pieces_recues(): array
{
    $out = [];
    foreach (['fichier', 'fichiers', 'file'] as $champ) {
        $f = $_FILES[$champ] ?? null;
        if (!$f) {
            continue;
        }
        $noms = (array) $f['name'];
        foreach ($noms as $i => $nom) {
            $err = (int) ((array) $f['error'])[$i];
            $tmp = (string) ((array) $f['tmp_name'])[$i];
            $msg = match ($err) {
                UPLOAD_ERR_OK => null,
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'trop lourd pour le serveur (limite ' . ini_get('upload_max_filesize') . ')',
                UPLOAD_ERR_PARTIAL => 'envoi interrompu',
                UPLOAD_ERR_NO_FILE => 'aucun fichier',
                default => 'erreur d\'envoi (' . $err . ')',
            };
            if ($err === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $out[] = ['nom' => (string) $nom, 'chemin' => $msg === null ? $tmp : null, 'erreur' => $msg];
        }
    }
    return $out;
}

// ------------------------------------------------------------------ Transfert d'une demande

/**
 * Transfère une demande à une personne ou une boîte de l'équipe : elle change de service si besoin,
 * repart « à traiter » chez son nouveau destinataire, qui reçoit l'e-mail (et le SMS pour le SAV).
 * Le client n'est pas prévenu : c'est une affaire interne.
 */
function ma_rep_transferer(PDO $db, array $dem, array $cible, string $par, string $message = ''): array
{
    $svcCible = ['sav' => 'SAV', 'finance' => 'FINANCE', 'commerce' => 'COMMERCIAL', 'rh' => 'RH'][ma_contact_service($cible)] ?? $dem['service'];
    $sms = $svcCible === 'SAV' ? (ma_mobile_sms($cible['mobile'] ?? null) ?? '') : '';
    $maj = ['service' => $svcCible, 'destinataires' => $cible['nom'], 'dest_to' => implode(';', ma_liste_emails($cible['email'] ?? null)),
        'dest_cc' => '', 'dest_sms' => $sms, 'statut' => 'a_traiter', 'pris_par' => null, 'pris_at' => null,
        'regle_libelle' => 'Transférée par ' . ($par ?: 'l\'équipe')];
    $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($maj)));
    $db->prepare("UPDATE rep_demandes SET $sets WHERE id = ?")->execute([...array_values($maj), $dem['id']]);
    $st = $db->prepare('SELECT * FROM rep_demandes WHERE id = ?');
    $st->execute([$dem['id']]);
    $apres = $st->fetch();
    $lien = ma_rep_liens($db, $apres)['interne'];
    $contenu = ma_rep_message($apres, [
        'marque_libelle' => $apres['marque'] ?? '', 'nature_libelle' => '', 'service' => ma_rep_service($svcCible), 'marque' => $apres['marque_norm'] ?? '',
        'type_client' => $apres['type_client'] ?? 'direct', 'urgent' => $apres['priorite'] === 'URGENT' && $svcCible === 'SAV',
        'departement' => $apres['departement'], 'personnes' => [$cible], 'url' => ma_url_base($db), 'lien_interne' => $lien,
        'transfert' => 'Transférée par ' . ($par ?: 'l\'équipe') . ($message !== '' ? ' : « ' . $message . ' »' : '.'),
    ]);
    $envoi = 'aucune adresse';
    if ($maj['dest_to'] !== '') {
        $envoi = ma_webhook_suivi($db, ['evenement' => 'transfert', 'demande_id' => (int) $apres['id'], 'mobile' => false, 'tel' => '',
            'email' => str_replace(';', ',', $maj['dest_to']), 'objet' => 'Demande transférée — ' . $contenu['objet'], 'html' => $contenu['mail_html'],
            'texte' => '', 'lien' => $lien, 'sms' => $sms, 'sms_texte' => $contenu['sms_texte']]);
    }
    $envois = array_values(array_map(fn($a) => ['canal' => 'E-mail', 'a' => $a], ma_liste_emails($cible['email'] ?? null)));
    // Portable connu (vendeur sur la route…) et pas déjà de SMS : la demande part aussi sur son WhatsApp.
    if ($sms === '' && empty($cible['cloturer']) && ($wa = ma_rep_whatsapp_equipe($db, $apres, $cible['mobile'] ?? null))) {
        $envois[] = ['canal' => 'WhatsApp', 'a' => $wa];
    }
    // Adresse hors équipe (RH, partenaire…) : la suite se fait chez elle, la demande peut être close ici.
    if (!empty($cible['cloturer']) && $apres['statut'] !== 'traite') {
        $db->prepare("UPDATE rep_demandes SET statut = 'traite', traite_at = ?, traite_par = ? WHERE id = ?")
            ->execute([ma_now(), $par ?: null, $apres['id']]);
        $st->execute([$dem['id']]);
        $apres = $st->fetch();
    }
    if ($sms !== '') {
        $envois[] = ['canal' => 'SMS', 'a' => ma_tel_lisible($sms)];
    }
    ma_rep_evenement($db, (int) $apres['id'], 'transferee', $par ?: null, 'plateforme', 'Transférée à ' . $cible['nom']
        . ($svcCible !== $dem['service'] ? ', passée au ' . ma_rep_service_libelle($svcCible) : '')
        . (!empty($cible['cloturer']) ? ' — close ici, la suite se fait hors plateforme' : ''),
        ['envois' => $envois, 'texte' => $message, 'envoi' => $envoi, 'avant' => $dem['destinataires']]);
    ma_rep_prevenir_anciens($db, $dem, $apres, $cible, $par, $message);
    return $apres;
}

/** L'adresse est-elle celle de cette personne ? (cedric.beranger@… pour « Cédric Béranger ») */
function ma_email_de(string $adresse, string $nom): bool
{
    $mots = fn(string $t) => array_values(array_filter(preg_split('/[^a-z0-9]+/', ma_plat($t)) ?: [], fn($x) => $x !== ''));
    $local = $mots((string) strstr($adresse, '@', true));
    $n = $mots($nom);
    if (count($n) < 2 || !$local) {
        return false;
    }
    sort($local);
    sort($n);
    return $local === $n;
}

/**
 * Prise en charge d'une demande envoyée à plusieurs adresses : les autres destinataires (À et copie) sont
 * prévenus que quelqu'un s'en occupe et qu'ils n'ont rien à faire. Pas celui qui la prend. Un e-mail par adresse.
 */
function ma_rep_prevenir_prise(PDO $db, array $dem, string $qui): array
{
    $qui = trim($qui);
    if ($qui === '') {
        return [];
    }
    $adresses = ma_liste_emails(($dem['dest_to'] ?? '') . ';' . ($dem['dest_cc'] ?? ''));
    $q = $db->prepare('SELECT email FROM rep_contacts WHERE lower(nom) = lower(?) AND email LIKE ? LIMIT 1');
    $q->execute([$qui, '%@%']);
    $adresses = array_diff_key($adresses, ma_liste_emails((string) ($q->fetchColumn() ?: '')));
    // Personne hors équipe (demande transférée à une adresse saisie à la main) : prenom.nom@ est la sienne.
    $adresses = array_filter($adresses, fn($a) => !ma_email_de($a, $qui));
    if (!$adresses) {
        return [];
    }
    [$materiel, $sujet] = ma_rep_objet_client($dem);
    $client = trim((string) ($dem['societe'] ?: $dem['contact'] ?: 'Client'));
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $html = ma_mail_gabarit([
        'surtitre' => 'Pour information',
        'titre' => 'Demande n° ' . $dem['id'] . ' prise en charge par ' . $qui,
        'corps' => '<p style="margin:0 0 12px">Bonjour,</p><p style="margin:0">La demande n° ' . (int) $dem['id'] . ' qui vous a été envoyée est prise en charge par <b>'
            . $e($qui) . '</b> depuis ' . $e(ma_date_fr(ma_now())) . ". Vous n'avez rien à faire de votre côté.</p>",
        'fiche' => ma_mail_fiche([['Demande', 'n° ' . $dem['id'], false], ['Client', $client, false], ['Matériel', $materiel, false], ['Objet', $sujet, false]]),
        'pied' => 'Multiair — message automatique de la plateforme des demandes.',
    ]);
    $objet = 'Pour information — demande n° ' . $dem['id'] . ' prise en charge par ' . $qui;
    $envois = [];
    $statuts = [];
    foreach ($adresses as $adresse) {
        $statuts[] = ma_webhook_suivi($db, ['evenement' => 'prise_info', 'demande_id' => (int) $dem['id'], 'mobile' => false, 'tel' => '',
            'email' => $adresse, 'objet' => $objet, 'html' => $html, 'texte' => '', 'lien' => '']);
        $envois[] = ['canal' => 'E-mail', 'a' => $adresse];
    }
    $echecs = array_filter($statuts, fn($s) => $s !== 'envoyé');
    ma_rep_evenement($db, (int) $dem['id'], 'info_prise', 'Plateforme', 'plateforme',
        'Autres destinataires prévenus de la prise en charge : ' . implode(', ', array_values($adresses)),
        ['envois' => $envois, 'envoi' => $echecs ? implode(', ', array_unique($echecs)) : 'envoyé']);
    return array_values($adresses);
}

/**
 * Demande transférée : celui qui l'a transférée est prévenu quand le destinataire la prend en charge et quand
 * il la marque traitée (« dis-moi quand c'est ok »), même si ce destinataire n'a pas de compte.
 */
function ma_rep_prevenir_transfereur(PDO $db, array $dem, string $etape, string $qui): ?string
{
    $q = $db->prepare("SELECT qui FROM rep_evenements WHERE demande_id = ? AND type = 'transferee' AND qui IS NOT NULL AND qui != '' ORDER BY id DESC LIMIT 1");
    $q->execute([(int) $dem['id']]);
    $auteur = trim((string) $q->fetchColumn());
    if ($auteur === '' || ma_plat($auteur) === ma_plat($qui)) {
        return null;
    }
    $c = $db->prepare('SELECT email FROM rep_contacts WHERE lower(nom) = lower(?) AND email LIKE ? LIMIT 1');
    $c->execute([$auteur, '%@%']);
    $adresse = array_values(ma_liste_emails((string) ($c->fetchColumn() ?: '')))[0] ?? '';
    if ($adresse === '' || isset(ma_liste_emails(($dem['dest_to'] ?? '') . ';' . ($dem['dest_cc'] ?? ''))[strtolower($adresse)])) {
        return null;
    }
    $quiAff = trim($qui) !== '' ? trim($qui) : (string) ($dem['destinataires'] ?? 'le destinataire');
    $verbe = $etape === 'traitee' ? 'traitée' : 'prise en charge';
    [$materiel, $sujet] = ma_rep_objet_client($dem);
    $client = trim((string) ($dem['societe'] ?: $dem['contact'] ?: 'Client'));
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $html = ma_mail_gabarit([
        'surtitre' => 'Suivi de votre transfert',
        'titre' => 'Demande n° ' . $dem['id'] . ' ' . $verbe . ' par ' . $quiAff,
        'corps' => '<p style="margin:0 0 12px">Bonjour,</p><p style="margin:0">La demande n° ' . (int) $dem['id'] . ' que vous avez transférée est <b>'
            . $e($verbe) . '</b> par ' . $e($quiAff) . ', ' . $e(ma_date_fr(ma_now())) . '.'
            . ($etape === 'traitee' ? ' Le client a été prévenu.' : ' Vous serez prévenu quand elle sera traitée.') . '</p>',
        'fiche' => ma_mail_fiche([['Demande', 'n° ' . $dem['id'], false], ['Client', $client, false], ['Matériel', $materiel, false], ['Objet', $sujet, false]]),
        'bouton' => ['Voir la demande', ma_url_base($db) . 'index.php#demande/' . (int) $dem['id']],
        'pied' => 'Multiair — message automatique de la plateforme des demandes.',
    ]);
    $envoi = ma_webhook_suivi($db, ['evenement' => 'transfert_suivi', 'demande_id' => (int) $dem['id'], 'mobile' => false, 'tel' => '',
        'email' => $adresse, 'objet' => 'Demande n° ' . $dem['id'] . ' ' . $verbe . ' par ' . $quiAff, 'html' => $html, 'texte' => '', 'lien' => '']);
    ma_rep_evenement($db, (int) $dem['id'], 'info_transfert', 'Plateforme', 'plateforme', $auteur . ' prévenu : demande ' . $verbe . ' par ' . $quiAff,
        ['envois' => [['canal' => 'E-mail', 'a' => $adresse]], 'envoi' => $envoi]);
    return $adresse;
}

/**
 * WhatsApp à une personne de l'équipe (vendeur sur la route…) : modèle Meta approuvé « multiair_demande_equipe »,
 * avec le bouton « Ouvrir la demande » vers la page sans mot de passe. Envoyé par le scénario Make de suivi.
 * Interrupteur : paramètre rep_whatsapp_equipe (« Équipe et accès »). Rend le numéro lisible si envoyé, sinon null.
 */
function ma_rep_whatsapp_equipe(PDO $db, array $dem, ?string $mobile): ?string
{
    if (ma_param($db, 'rep_whatsapp_equipe', '0') !== '1') {
        return null;
    }
    $m = ma_mobile_sms($mobile);
    if (!$m) {
        return null;
    }
    // Paramètres d'un modèle WhatsApp : une ligne, sans guillemets (ils sont insérés tels quels dans le JSON de Make).
    $propre = function (string $t, int $max): string {
        $t = trim(preg_replace('/\s+/u', ' ', str_replace(['"', '\\', "\t"], ["'", '/', ' '], $t)));
        return mb_strlen($t) > $max ? mb_substr($t, 0, $max - 1) . '…' : ($t !== '' ? $t : '—');
    };
    [$materiel, $sujet] = ma_rep_objet_client($dem);
    $client = (string) ($dem['societe'] ?: $dem['contact'] ?: 'Client');
    $statut = ma_webhook_suivi($db, ['evenement' => 'equipe_whatsapp', 'demande_id' => (int) $dem['id'], 'mobile' => false, 'tel' => '', 'email' => '',
        'texte' => '', 'objet' => '', 'html' => '', 'lien' => '',
        'wa_to' => ltrim($m, '+'), 'wa_modele' => ma_param($db, 'wa_modele_equipe', 'multiair_demande_equipe'),
        'wa_p1' => (string) (int) $dem['id'], 'wa_p2' => $propre($client, 60), 'wa_p3' => $propre(trim($materiel . ' — ' . $sujet, ' —') ?: 'Demande', 90),
        'wa_url' => (string) $dem['jeton_interne']]);
    return str_starts_with($statut, 'échec') ? null : ma_tel_lisible($m);
}

/**
 * Après un transfert : ceux qui avaient reçu la demande (et la personne qui l'avait prise) sont prévenus
 * qu'elle est partie ailleurs et qu'ils n'ont plus rien à faire. Ni le nouveau destinataire, ni celui
 * qui a transféré (il le sait). Un e-mail par adresse.
 */
function ma_rep_prevenir_anciens(PDO $db, array $avant, array $apres, array $cible, string $par, string $message = ''): array
{
    $anciens = ma_liste_emails(($avant['dest_to'] ?? '') . ';' . ($avant['dest_cc'] ?? ''));
    $parNom = function (string $nom) use ($db): ?string {
        if (trim($nom) === '') {
            return null;
        }
        $q = $db->prepare('SELECT email FROM rep_contacts WHERE lower(nom) = lower(?) AND email LIKE ? LIMIT 1');
        $q->execute([trim($nom), '%@%']);
        return ($e = $q->fetchColumn()) ? (string) $e : null;
    };
    if ($e = $parNom((string) ($avant['pris_par'] ?? ''))) {
        $anciens += ma_liste_emails($e);
    }
    $exclus = ma_liste_emails(($cible['email'] ?? '') . ';' . ($apres['dest_to'] ?? '') . ';' . ($parNom($par) ?? ''));
    $anciens = array_diff_key($anciens, $exclus);
    if (!$anciens) {
        return [];
    }
    [$materiel, $sujet] = ma_rep_objet_client($avant);
    $client = trim((string) ($avant['societe'] ?: $avant['contact'] ?: 'Client'));
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $qui = $par !== '' ? $par : 'la plateforme';
    $html = ma_mail_gabarit([
        'surtitre' => 'Pour information',
        'titre' => 'Demande n° ' . $avant['id'] . ' transférée à ' . $cible['nom'],
        'corps' => '<p style="margin:0 0 12px">Bonjour,</p><p style="margin:0">La demande n° ' . (int) $avant['id'] . ' qui vous avait été envoyée a été transférée à <b>'
            . $e($cible['nom']) . '</b> par ' . $e($qui) . ', ' . $e(ma_date_fr(ma_now())) . '. Vous n\'avez rien à faire : '
            . (!empty($cible['cloturer']) ? 'la suite se fait chez ce destinataire.' : 'c\'est ' . $e($cible['nom']) . ' qui s\'en occupe désormais.') . '</p>'
            . ($message !== '' ? '<p style="margin:12px 0 0">Message joint au transfert : « ' . $e($message) . ' »</p>' : ''),
        'fiche' => ma_mail_fiche([['Demande', 'n° ' . $avant['id'], false], ['Client', $client, false], ['Matériel', $materiel, false], ['Objet', $sujet, false]]),
        'pied' => 'Multiair — message automatique de la plateforme des demandes.',
    ]);
    $objet = 'Pour information — demande n° ' . $avant['id'] . ' transférée à ' . $cible['nom'];
    $envois = [];
    $statuts = [];
    foreach ($anciens as $adresse) {
        $statuts[] = ma_webhook_suivi($db, ['evenement' => 'transfert_info', 'demande_id' => (int) $avant['id'], 'mobile' => false, 'tel' => '',
            'email' => $adresse, 'objet' => $objet, 'html' => $html, 'texte' => '', 'lien' => '']);
        $envois[] = ['canal' => 'E-mail', 'a' => $adresse];
    }
    $echecs = array_filter($statuts, fn($s) => $s !== 'envoyé');
    ma_rep_evenement($db, (int) $avant['id'], 'info_transfert', 'Plateforme', 'plateforme',
        'Anciens destinataires prévenus du transfert : ' . implode(', ', array_values($anciens)),
        ['envois' => $envois, 'envoi' => $echecs ? implode(', ', array_unique($echecs)) : 'envoyé']);
    return array_values($anciens);
}

// ------------------------------------------------------------------ Relances internes des demandes
//
// Une demande « à traiter » ou « en cours » sans action de l'équipe depuis 24 h : rappel à la personne
// qui l'a prise (sinon à ses destinataires) ; 48 h : second rappel ; 72 h : alerte à l'administrateur.
// Les samedis et dimanches ne comptent pas. Une action de l'équipe (prise en charge, note, rappel prévu,
// transfert, modification…) remet le compteur à zéro ; un rappel client prévu plus tard le suspend.

/** Heures écoulées depuis une date, samedis et dimanches non comptés. */
function ma_heures_ouvrees(string $depuis, ?int $maintenant = null): float
{
    $t = strtotime($depuis);
    $fin = $maintenant ?? time();
    if (!$t || $t >= $fin) {
        return 0.0;
    }
    $total = 0;
    while ($t < $fin) {
        $bout = min(strtotime('tomorrow', $t), $fin);
        if ((int) date('N', $t) <= 5) {
            $total += $bout - $t;
        }
        $t = $bout;
    }
    return $total / 3600;
}

/**
 * Date de la dernière action de l'équipe sur une demande : arrivée, prise en charge, réouverture, ou
 * événement fait par une personne depuis la plateforme ou le lien interne. Les appels du client et les
 * étapes automatiques (Claire, Make, la plateforme) ne comptent pas. Un rappel prévu passé compte aussi.
 */
function ma_rep_derniere_action(PDO $db, array $dem): string
{
    $dates = [(string) $dem['created_at']];
    if (!empty($dem['pris_at'])) {
        $dates[] = (string) $dem['pris_at'];
    }
    $st = $db->prepare("SELECT MAX(date) FROM rep_evenements WHERE demande_id = ? AND (type = 'rouverte'
        OR (type IN ('prise_en_charge', 'modifiee', 'rappel', 'note', 'transferee', 'piece', 'traitee', 'reponse')
            AND via IN ('plateforme', 'lien_equipe') AND COALESCE(qui, '') NOT IN ('', 'Claire', 'Plateforme', 'Make')))");
    $st->execute([(int) $dem['id']]);
    if ($d = $st->fetchColumn()) {
        $dates[] = (string) $d;
    }
    if (!empty($dem['rappel_prevu']) && strtotime((string) $dem['rappel_prevu']) <= time()) {
        $dates[] = date('Y-m-d H:i:s', strtotime((string) $dem['rappel_prevu']));
    }
    return max($dates);
}

/** Adresses à relancer : la personne qui a pris la demande, sinon ses destinataires, sinon l'adresse de repli. */
function ma_rep_relance_adresses(PDO $db, array $dem): array
{
    $qui = trim((string) ($dem['pris_par'] ?? ''));
    if ($dem['statut'] === 'en_cours' && $qui !== '') {
        $st = $db->prepare('SELECT email FROM rep_contacts WHERE nom = ? AND actif = 1 ORDER BY id LIMIT 1');
        $st->execute([$qui]);
        $a = ma_liste_emails((string) $st->fetchColumn());
        if ($a) {
            return array_values($a);
        }
    }
    $a = ma_liste_emails(str_replace(';', ',', ($dem['dest_to'] ?? '') . ',' . ($dem['dest_cc'] ?? '')));
    return array_values($a ?: ma_liste_emails(ma_param($db, 'rep_repli_email', 'cyril.mortier@airwco.com')));
}

/**
 * Passe des relances internes (appelé par Make toutes les heures en semaine). Chaque relance est d'abord
 * inscrite dans l'historique de la demande (type relance_equipe), puis envoyée : un passage rejoué ou
 * concurrent ne renvoie rien. Une demande déjà à 72 h au premier passage reçoit seulement l'alerte.
 * Ne suit que les demandes arrivées depuis `rep_relances_equipe_depuis` (fixé au premier passage à
 * 7 jours avant) : l'ancien stock n'inonde pas l'administrateur. $envoyer = false : aperçu sans rien écrire.
 */
function ma_rep_relances_equipe(PDO $db, bool $envoyer = true): array
{
    if (ma_param($db, 'rep_relances_equipe_actif', '1') === '0') {
        return ['ok' => true, 'actif' => false, 'rappels' => [], 'alertes' => []];
    }
    $verrou = null;
    if ($envoyer) {
        $verrou = fopen(dirname(ma_config()['db_path']) . '/relances_equipe.lock', 'c');
        if (!$verrou || !flock($verrou, LOCK_EX | LOCK_NB)) {
            return ['ok' => true, 'deja_en_cours' => true, 'rappels' => [], 'alertes' => []];
        }
    }
    try {
        $depuis = ma_param($db, 'rep_relances_equipe_depuis');
        if ($depuis === '') {
            $depuis = date('Y-m-d H:i:s', time() - 7 * 86400);
            if ($envoyer) {
                $db->prepare("INSERT OR REPLACE INTO parametres(cle, valeur) VALUES ('rep_relances_equipe_depuis', ?)")->execute([$depuis]);
            }
        }
        $seuil = max(1, (int) ma_param($db, 'rep_relances_equipe_heures', '24'));
        $st = $db->prepare("SELECT * FROM rep_demandes WHERE statut IN ('a_traiter', 'en_cours') AND created_at >= ? ORDER BY id");
        $st->execute([$depuis]);
        $dejaEnvoye = $db->prepare("SELECT detail FROM rep_evenements WHERE demande_id = ? AND type = 'relance_equipe' AND date >= ?");
        $base = ma_url_base($db);
        $destAlerte = array_values(ma_liste_emails(ma_param($db, 'rep_relances_alerte_email', ma_param($db, 'rep_repli_email', 'cyril.mortier@airwco.com'))));
        $rappels = [];
        $alertes = [];
        foreach ($st->fetchAll() as $dem) {
            if (!empty($dem['rappel_prevu']) && strtotime((string) $dem['rappel_prevu']) > time()) {
                continue;
            }
            $ref = ma_rep_derniere_action($db, $dem);
            $h = ma_heures_ouvrees($ref);
            $palier = min(3, (int) floor($h / $seuil));
            if ($palier < 1) {
                continue;
            }
            $dejaEnvoye->execute([(int) $dem['id'], $ref]);
            $fait = 0;
            foreach ($dejaEnvoye->fetchAll(PDO::FETCH_COLUMN) as $det) {
                $fait = max($fait, (int) (json_decode((string) $det, true)['niveau'] ?? 0));
            }
            if ($fait >= $palier) {
                continue;
            }
            $prise = $dem['statut'] === 'en_cours';
            $etat = $prise ? 'prise en charge par ' . (trim((string) $dem['pris_par']) ?: 'l\'équipe') . ' mais pas encore traitée'
                : 'pas encore prise en charge';
            $heures = $palier * $seuil;
            $ligne = ['id' => (int) $dem['id'], 'niveau' => $palier, 'heures' => round($h, 1), 'depuis' => $ref, 'etat' => $etat,
                'service' => $dem['service'], 'societe' => $dem['societe'], 'chez' => $prise ? $dem['pris_par'] : $dem['destinataires'],
                'recue' => $dem['created_at'], 'lien' => ma_rep_liens($db, $dem)['interne'] ?: $base];
            if ($palier < 3) {
                $ligne['a'] = ma_rep_relance_adresses($db, $dem);
                $rappels[] = $ligne;
            } else {
                $alertes[] = $ligne;
            }
            if (!$envoyer) {
                continue;
            }
            // Inscrite AVANT l'envoi : si l'envoi échoue, elle n'est pas renvoyée en boucle.
            ma_rep_evenement($db, (int) $dem['id'], 'relance_equipe', 'Plateforme', 'plateforme',
                ($palier < 3 ? 'Rappel à l\'équipe : ' : 'Alerte à l\'administrateur : ') . $etat . ', sans action depuis ' . $heures . ' h',
                ['niveau' => $palier, 'heures' => round($h, 1), 'depuis' => $ref,
                    'envois' => array_map(fn($a) => ['canal' => 'E-mail', 'a' => $a], $ligne['a'] ?? $destAlerte)]);
        }
        if (!$envoyer) {
            return ['ok' => true, 'apercu' => true, 'depuis' => $depuis, 'rappels' => $rappels, 'alertes' => $alertes];
        }

        // Rappels à l'équipe : le mail habituel de la demande, avec un bandeau de rappel.
        $echecs = 0;
        foreach ($rappels as $r) {
            $q = $db->prepare('SELECT * FROM rep_demandes WHERE id = ?');
            $q->execute([$r['id']]);
            $dem = $q->fetch();
            $svc = ma_rep_service($dem['service']);
            $heures = $r['niveau'] * $seuil;
            $contenu = ma_rep_message($dem, [
                'marque_libelle' => $dem['marque'] ?? '', 'nature_libelle' => '', 'service' => $svc, 'marque' => $dem['marque_norm'] ?? '',
                'type_client' => $dem['type_client'] ?? 'direct', 'urgent' => $dem['priorite'] === 'URGENT' && $svc === 'sav',
                'departement' => $dem['departement'], 'personnes' => array_map(fn($n) => ['nom' => $n], array_filter([(string) $r['chez']])),
                'url' => $base, 'lien_interne' => $r['lien'], 'surtitre' => ($r['niveau'] === 1 ? 'Rappel' : 'Second rappel') . ' — ' . $heures . ' h',
                'transfert' => 'Rappel : demande n° ' . $dem['id'] . ' reçue ' . ma_date_fr($dem['created_at']) . ', ' . $r['etat']
                    . ' (aucune action depuis ' . $heures . ' h ouvrées). Sans action dans les ' . $seuil * (3 - $r['niveau'])
                    . ' h, l\'administrateur sera prévenu.',
            ]);
            foreach ($r['a'] as $adresse) {
                $envoi = ma_webhook_suivi($db, ['evenement' => 'rappel_equipe', 'demande_id' => $r['id'], 'mobile' => false, 'tel' => '',
                    'email' => $adresse, 'objet' => 'RAPPEL ' . $heures . ' h — demande n° ' . $r['id'] . ' — ' . $contenu['objet'],
                    'html' => $contenu['mail_html'], 'texte' => '', 'lien' => $r['lien']]);
                if ($envoi !== 'envoyé') {
                    $echecs++;
                }
            }
        }

        // Alerte à l'administrateur : un seul e-mail récapitulatif pour toutes les demandes à 72 h.
        $envoiAlerte = '';
        if ($alertes) {
            $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
            $lignes = '';
            foreach ($alertes as $a) {
                $lignes .= '<tr><td style="padding:8px 10px;border-bottom:1px solid #e5e9ef;white-space:nowrap"><a href="' . $e($a['lien']) . '" style="color:#0f2f52;font-weight:700">n° '
                    . $a['id'] . '</a></td><td style="padding:8px 10px;border-bottom:1px solid #e5e9ef">' . $e(ma_rep_service_libelle($a['service'])) . '<br>'
                    . $e($a['societe'] ?: 'Société non précisée') . '</td><td style="padding:8px 10px;border-bottom:1px solid #e5e9ef">' . $e($a['chez'] ?: '—')
                    . '<br><span style="color:#5b6675">' . $e($a['etat']) . '</span></td><td style="padding:8px 10px;border-bottom:1px solid #e5e9ef;white-space:nowrap">reçue '
                    . $e(ma_date_fr($a['recue'])) . '<br><b>' . (int) floor($a['heures']) . ' h</b> sans action</td></tr>';
            }
            $html = ma_mail_gabarit([
                'surtitre' => 'Alerte 72 h',
                'bandeau' => count($alertes) . ' demande' . (count($alertes) > 1 ? 's' : '') . ' sans action de l\'équipe depuis 72 h ouvrées',
                'titre' => 'Demandes à reprendre en main',
                'corps' => '<p style="margin:0 0 12px">Aucune action de l\'équipe (prise en charge, note, rappel prévu, transfert…) sur ces demandes depuis 72 h ouvrées.</p>'
                    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;border-collapse:collapse">' . $lignes . '</table>',
                'bouton' => ['Ouvrir la plateforme Multiair', $base],
                'pied' => 'Plateforme Multiair — samedis et dimanches non comptés. Une action de l\'équipe sur la demande remet le compteur à zéro.',
            ]);
            foreach ($destAlerte as $adresse) {
                $envoiAlerte = ma_webhook_suivi($db, ['evenement' => 'alerte_72h', 'demande_id' => 0, 'mobile' => false, 'tel' => '',
                    'email' => $adresse, 'objet' => 'ALERTE 72 h — ' . count($alertes) . ' demande' . (count($alertes) > 1 ? 's' : '') . ' sans action ('
                        . implode(', ', array_map(fn($a) => 'n° ' . $a['id'], $alertes)) . ')', 'html' => $html, 'texte' => '', 'lien' => $base]);
                if ($envoiAlerte !== 'envoyé') {
                    $echecs++;
                }
            }
        }
        if ($rappels || $alertes) {
            $db->prepare('INSERT INTO executions_log(scenario, date, statut, type_evenement, resume) VALUES (?,?,?,?,?)')
                ->execute(['plateforme', ma_now(), $echecs ? 'erreur' : 'ok', 'relances_equipe',
                    count($rappels) . ' rappel(s) à l\'équipe, ' . count($alertes) . ' alerte(s) 72 h'
                    . ($rappels ? ' — rappels : ' . implode(', ', array_map(fn($r) => 'n° ' . $r['id'] . ' (' . $r['niveau'] * $seuil . ' h)', $rappels)) : '')
                    . ($alertes ? ' — alertes : ' . implode(', ', array_map(fn($a) => 'n° ' . $a['id'], $alertes)) : '')
                    . ($echecs ? ' — ' . $echecs . ' envoi(s) en échec' : '')]);
        }
        return ['ok' => true, 'depuis' => $depuis, 'rappels' => $rappels, 'alertes' => $alertes, 'echecs' => $echecs];
    } finally {
        if ($verrou) {
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }
    }
}

// ------------------------------------------------------------------ Base clients et reconnaissance

/** Numéro utilisable pour reconnaître quelqu'un (chiffres uniquement, 9 à 15), sinon null. */
function ma_tel_cle(?string $tel): ?string
{
    $t = ma_tel($tel);
    return $t && preg_match('/^\d{9,15}$/', $t) ? $t : null;
}

/**
 * Rattache une demande à la fiche de son client (même numéro, sinon même e-mail), crée la fiche au
 * besoin, et la met à jour avec ce que la demande apprend de plus récent. Les compteurs sont recalculés.
 */
function ma_client_rattacher(PDO $db, int $demandeId): ?int
{
    $st = $db->prepare('SELECT * FROM rep_demandes WHERE id = ?');
    $st->execute([$demandeId]);
    $d = $st->fetch();
    if (!$d) {
        return null;
    }
    $tel = ma_tel_cle($d['tel'] ?? null);
    $email = str_contains((string) ($d['email'] ?? ''), '@') ? mb_strtolower(trim((string) $d['email'])) : null;
    if (!$tel && !$email) {
        return null;
    }
    $c = $tel ? ma_client_par_tel($db, $tel) : null;
    if (!$c && $email) {
        $q = $db->prepare('SELECT * FROM rep_clients WHERE lower(email) = ? ORDER BY id LIMIT 1');
        $q->execute([$email]);
        $c = $q->fetch() ?: null;
        // Même e-mail mais un autre numéro déjà connu : boîte commune (sav@, contact@…), c'est peut-être un collègue,
        // fiche séparée. Adresse personnelle de la même personne : c'est elle, son nouveau numéro s'ajoute à sa fiche.
        if ($c && $tel && $c['tel'] && $c['tel'] !== $tel) {
            if (ma_email_personnel($email, $c['contact']) && ma_client_meme_personne($c['contact'], $d['contact'] ?? null)) {
                $c['autres_tels'] = implode(',', array_values(array_unique([...ma_csv($c['autres_tels'] ?? ''), $tel])));
                $db->prepare('UPDATE rep_clients SET autres_tels = ?, updated_at = ? WHERE id = ?')->execute([$c['autres_tels'], ma_now(), $c['id']]);
                $db->prepare('INSERT INTO executions_log(scenario, date, statut, type_evenement, resume) VALUES (?,?,?,?,?)')
                    ->execute(['plateforme', ma_now(), 'info', 'client_numero_ajoute', 'Fiche client ' . $c['id'] . ' (' . (trim(implode(' — ',
                        array_filter([$c['contact'], $c['societe']]))) ?: $email) . ') : nouveau numéro ' . ma_tel_lisible($tel) . ' ajouté (même e-mail personnel, demande '
                        . $demandeId . ')']);
            } else {
                $c = null;
            }
        }
    }
    $now = ma_now();
    if (!$c) {
        $id = ma_inserer($db, 'rep_clients', ['tel' => $tel, 'email' => $email, 'created_at' => $now, 'updated_at' => $now]);
        $q = $db->prepare('SELECT * FROM rep_clients WHERE id = ?');
        $q->execute([$id]);
        $c = $q->fetch();
    }
    $cid = (int) $c['id'];
    $db->prepare('UPDATE rep_demandes SET client_id = ? WHERE id = ?')->execute([$cid, $demandeId]);

    // Ce que l'on sait de plus récent, demande après demande (la plus récente l'emporte, les vides n'effacent rien).
    $q = $db->prepare('SELECT * FROM rep_demandes WHERE client_id = ? ORDER BY created_at, id');
    $q->execute([$cid]);
    $liste = $q->fetchAll();
    $maj = ['tel' => $c['tel'] ?: $tel, 'email' => $c['email'] ?: $email];
    $champs = ['contact' => 'contact', 'societe' => 'societe', 'type_client' => 'type_client', 'type_interlocuteur' => 'type_interlocuteur',
        'code_postal' => 'code_postal', 'departement' => 'departement', 'marque' => 'marque', 'modele' => 'modele', 'numero_serie' => 'numero_serie',
        'compte_distributeur' => 'compte_distributeur'];
    $corriges = ma_csv($c['champs_corriges'] ?? '');
    foreach ($corriges as $k) {
        unset($champs[$k]);
    }
    if (in_array('tel', $corriges, true)) {
        $maj['tel'] = $c['tel'];
    }
    if (in_array('email', $corriges, true)) {
        $maj['email'] = $c['email'];
    }
    foreach ($liste as $x) {
        foreach ($champs as $k => $col) {
            $v = trim((string) ($x[$col] ?? ''));
            if ($v !== '' && !in_array(ma_plat($v), ['inconnue', 'autre', 'non communique', 'societe non precisee'], true)) {
                if ($k === 'contact') {
                    // « Monsieur Mortier » : la civilité va dans sa colonne, et un nom seul ne remplace pas
                    // « Cyril Mortier » déjà connu.
                    [$civ, $v] = ma_civilite_de($v);
                    if ($civ && !in_array('civilite', $corriges, true)) {
                        $maj['civilite'] = $civ;
                    }
                    $avant = mb_strtolower((string) ($maj['contact'] ?? ''));
                    if ($v === '' || (!str_contains($v, ' ') && str_ends_with($avant, ' ' . mb_strtolower($v)))) {
                        continue;
                    }
                }
                $maj[$k] = $v;
            }
        }
    }
    $der = end($liste);
    $maj += [
        'nb_demandes' => count($liste),
        'nb_urgences' => count(array_filter($liste, fn($x) => $x['priorite'] === 'URGENT')),
        'premiere_demande' => $liste[0]['created_at'] ?? null,
        'derniere_demande' => $der['created_at'] ?? null,
        'derniere_demande_id' => $der['id'] ?? null,
        'updated_at' => $now,
    ];
    $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($maj)));
    $db->prepare("UPDATE rep_clients SET $sets WHERE id = ?")->execute([...array_values($maj), $cid]);
    ma_equipement_rattacher($db, $demandeId);
    return $cid;
}

/**
 * Ajoute au parc du client la machine citée par une demande, ou reconnaît celle qu'il a déjà : même
 * numéro de série, sinon même marque et même modèle sur le même site. Une nouvelle machine s'ajoute,
 * elle ne remplace jamais les autres.
 */
function ma_equipement_rattacher(PDO $db, int $demandeId): ?int
{
    $st = $db->prepare('SELECT * FROM rep_demandes WHERE id = ?');
    $st->execute([$demandeId]);
    $d = $st->fetch();
    if (!$d || !$d['client_id']) {
        return null;
    }
    $marque = in_array(ma_plat($d['marque'] ?? ''), ['', 'inconnue', 'autre', 'a qualifier'], true) ? '' : trim((string) $d['marque']);
    $modele = trim((string) ($d['modele'] ?? ''));
    $serie = trim((string) ($d['numero_serie'] ?? ''));
    if ($marque === '' && $modele === '' && $serie === '') {
        return null;
    }
    $site = trim((string) ($d['code_postal'] ?? ''));
    $cid = (int) $d['client_id'];
    $eq = null;
    $parc = $db->prepare('SELECT * FROM rep_equipements WHERE client_id = ? ORDER BY id');
    $parc->execute([$cid]);
    $plat = fn($v) => preg_replace('/[^a-z0-9]/', '', ma_plat($v));
    foreach ($parc->fetchAll() as $e) {
        if ($serie !== '' && $plat($e['numero_serie']) === $plat($serie)) {
            $eq = $e;
            break;
        }
        $memeModele = $modele !== '' && $plat($e['modele']) === $plat($modele);
        $memeMarque = $marque === '' || $e['marque'] === '' || $e['marque'] === null || ma_rep_marque($e['marque']) === ma_rep_marque($marque);
        $memeSite = $site === '' || (string) $e['code_postal'] === '' || (string) $e['code_postal'] === $site;
        if ($serie === '' || trim((string) $e['numero_serie']) === '') {
            if (($memeModele && $memeMarque && $memeSite) || ($modele === '' && trim((string) $e['modele']) === '' && $memeMarque && $memeSite && $marque !== '')) {
                $eq = $e;
                break;
            }
        }
    }
    $now = ma_now();
    if (!$eq) {
        $eid = ma_inserer($db, 'rep_equipements', ['client_id' => $cid, 'marque' => $marque ?: null, 'modele' => $modele ?: null,
            'numero_serie' => $serie ?: null, 'type_equipement' => $d['type_equipement'] ?: null, 'code_postal' => $site ?: null,
            'departement' => $d['departement'] ?: null, 'source' => 'auto', 'created_at' => $d['created_at'] ?: $now, 'updated_at' => $now]);
    } else {
        $eid = (int) $eq['id'];
        // On complète ce qui manquait, sans écraser ce qui a été saisi ou corrigé.
        $maj = [];
        foreach (['marque' => $marque, 'modele' => $modele, 'numero_serie' => $serie, 'code_postal' => $site,
            'type_equipement' => (string) ($d['type_equipement'] ?? ''), 'departement' => (string) ($d['departement'] ?? '')] as $k => $v) {
            if ($v !== '' && trim((string) $eq[$k]) === '') {
                $maj[$k] = $v;
            }
        }
        if ($maj) {
            $maj['updated_at'] = $now;
            $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($maj)));
            $db->prepare("UPDATE rep_equipements SET $sets WHERE id = ?")->execute([...array_values($maj), $eid]);
        }
    }
    $db->prepare('UPDATE rep_demandes SET equipement_id = ? WHERE id = ?')->execute([$eid, $demandeId]);
    ma_equipement_compter($db, $eid);
    return $eid;
}

function ma_equipement_compter(PDO $db, int $eid): void
{
    $db->prepare('UPDATE rep_equipements SET nb_demandes = (SELECT COUNT(*) FROM rep_demandes WHERE equipement_id = ?),
        derniere_demande = (SELECT MAX(created_at) FROM rep_demandes WHERE equipement_id = ?) WHERE id = ?')->execute([$eid, $eid, $eid]);
}

/** Réunit deux fiches d'une même personne : les demandes et les machines de l'autre passent sur celle-ci. */
function ma_clients_fusionner(PDO $db, int $garder, int $absorber): void
{
    if ($garder === $absorber) {
        return;
    }
    $db->prepare('UPDATE rep_demandes SET client_id = ? WHERE client_id = ?')->execute([$garder, $absorber]);
    $db->prepare('UPDATE rep_equipements SET client_id = ? WHERE client_id = ?')->execute([$garder, $absorber]);
    $st = $db->prepare('SELECT * FROM rep_clients WHERE id IN (?, ?)');
    $st->execute([$garder, $absorber]);
    $fiches = array_column($st->fetchAll(), null, 'id');
    $g = $fiches[$garder] ?? null;
    $a = $fiches[$absorber] ?? null;
    if ($g && $a) {
        // Ce qui manque à la fiche gardée est repris de l'autre ; les notes s'ajoutent.
        $maj = [];
        foreach (['tel', 'email', 'contact', 'societe', 'type_client', 'type_interlocuteur', 'code_postal', 'departement', 'compte_distributeur', 'statut_client'] as $k) {
            if (trim((string) $g[$k]) === '' && trim((string) $a[$k]) !== '') {
                $maj[$k] = $a[$k];
            }
        }
        if (trim((string) $a['notes']) !== '') {
            $maj['notes'] = trim(trim((string) $g['notes']) . "
" . trim((string) $a['notes']));
        }
        if ($maj) {
            $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($maj)));
            $db->prepare("UPDATE rep_clients SET $sets WHERE id = ?")->execute([...array_values($maj), $garder]);
        }
    }
    $db->prepare('DELETE FROM rep_clients WHERE id = ?')->execute([$absorber]);
    $d = $db->prepare('SELECT id FROM rep_demandes WHERE client_id = ? ORDER BY created_at DESC LIMIT 1');
    $d->execute([$garder]);
    if ($did = $d->fetchColumn()) {
        ma_client_rattacher($db, (int) $did);
    }
}

/** Constitution de la base : toutes les demandes sans fiche client, de la plus ancienne à la plus récente. */
function ma_clients_reprise(PDO $db): int
{
    $n = 0;
    foreach ($db->query('SELECT id FROM rep_demandes WHERE client_id IS NULL ORDER BY created_at, id')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if (ma_client_rattacher($db, (int) $id)) {
            $n++;
        }
    }
    return $n;
}

// ------------------------------------------------------------------ Base clients : saisie à la main et import d'une liste

/**
 * Fiche client d'un numéro : son numéro principal, sinon l'un de ses autres numéros (portable, fixe, standard).
 * $ordre : 'id' (la plus ancienne fiche, pour rattacher une demande) ou 'recent' (la dernière en contact).
 */
function ma_client_par_tel(PDO $db, ?string $tel, string $ordre = 'id'): ?array
{
    $tel = ma_tel_cle($tel);
    if (!$tel) {
        return null;
    }
    $tri = $ordre === 'recent' ? 'COALESCE(derniere_demande, created_at) DESC, id' : 'id';
    $q = $db->prepare("SELECT * FROM rep_clients WHERE tel = ? OR ',' || COALESCE(autres_tels, '') || ',' LIKE ?
        ORDER BY (tel = ?) DESC, $tri LIMIT 1");
    $q->execute([$tel, '%,' . $tel . ',%', $tel]);
    return $q->fetch() ?: null;
}

/** Les numéros d'un texte libre (« 01 23 45 67 89 / 06 12 34 56 78 ») : clés normalisées, sans doublon. */
function ma_tels_liste($texte): array
{
    $out = [];
    $t = str_replace(['(0)', '( 0 )'], '', (string) $texte);
    foreach (preg_split('#\s*(?:[/;,|\n]|\bou\b|\bet\b)\s*#iu', $t) ?: [] as $morceau) {
        $morceau = preg_replace('/\.0+$/', '', trim($morceau));
        // « 06 12 34 56 78 (Jean) », « Tél : 01 23… » : on garde le numéro.
        if (preg_match('/[^\d\s.\-+()]/u', $morceau) && preg_match('/(?:\+|00)?\d[\d\s.\-]{7,}\d/', $morceau, $m)) {
            $morceau = $m[0];
        }
        $chiffres = preg_replace('/\D/', '', $morceau);
        // Deux numéros français collés (« 0123456789 0612345678 ») : on les sépare.
        $candidats = strlen($chiffres) === 20 && $chiffres[0] === '0' && $chiffres[10] === '0'
            ? [substr($chiffres, 0, 10), substr($chiffres, 10)] : [$morceau];
        foreach ($candidats as $x) {
            if (($k = ma_tel_cle($x)) && !in_array($k, $out, true)) {
                $out[] = $k;
            }
        }
    }
    return $out;
}

/**
 * Ce qu'une saisie (formulaire ou ligne d'import) dit d'un client, remis au propre : civilité, nom, société,
 * numéros (le premier est le principal), e-mail, site, type, compte, machine et note.
 */
/**
 * Marques distribuées (« ABAC, Worthington », « abac / mauguière », liste de codes…) → codes de la liste des marques,
 * marque prioritaire en tête. La prioritaire s'ajoute à la liste si besoin ; une seule marque est la prioritaire.
 * Rend [codes séparés par des virgules ou null, code prioritaire ou null].
 */
function ma_client_marques($brut, $prio = null): array
{
    $liste = is_array($brut) ? $brut : (preg_split('/\s*(?:[,;\/+|]|\bet\b)\s*/u', (string) $brut) ?: []);
    $codes = [];
    foreach ($liste as $m) {
        $code = trim((string) $m) === '' ? '' : ma_rep_marque(trim((string) $m));
        if ($code !== '' && $code !== 'autre' && !in_array($code, $codes, true)) {
            $codes[] = $code;
        }
    }
    $p = trim((string) $prio) === '' ? '' : ma_rep_marque(trim((string) $prio));
    $p = $p === '' || $p === 'autre' ? null : $p;
    if (!$p && count($codes) === 1) {
        $p = $codes[0];
    }
    if ($p) {
        $codes = array_values(array_unique([$p, ...$codes]));
    }
    return [$codes ? implode(',', $codes) : null, $p];
}

/** « ABAC (prioritaire), Worthington Creyssensac » : pour Claire et les e-mails. */
function ma_client_marques_libelle(?string $codes, ?string $prio): string
{
    $noms = array_column(ma_rep_listes(ma_db())['marques'], 'libelle', 'code');
    return implode(', ', array_map(fn($k) => ($noms[$k] ?? $k) . ($k === $prio && count(ma_csv($codes)) > 1 ? ' (prioritaire)' : ''), ma_csv($codes)));
}

/**
 * Ce que dit la liste des distributeurs (table « distributeurs », par marque et vendeur) d'une fiche client :
 * même compte (zéros de tête ignorés), même e-mail ou même téléphone. Rend [marques (codes), vendeurs].
 */
function ma_client_liste_distributeurs(PDO $db, array $c): array
{
    static $index = null;
    if ($index === null) {
        $index = ['compte' => [], 'email' => [], 'tel' => []];
        $marques = ma_rep_listes($db)['marques'];
        $codes = [];
        foreach ($db->query('SELECT marque, vendeur, compte, email, telephone FROM distributeurs')->fetchAll() as $x) {
            $code = $codes[(string) $x['marque']] ??= ma_rep_marque((string) $x['marque'], null, $marques);
            $ligne = [$code === 'autre' ? '' : $code, trim((string) $x['vendeur'])];
            if (($k = ltrim(preg_replace('/\D/', '', (string) $x['compte']), '0')) !== '') {
                $index['compte'][$k][] = $ligne;
            }
            if (($k = mb_strtolower(trim((string) $x['email']))) !== '') {
                $index['email'][$k][] = $ligne;
            }
            if (($k = (string) ma_tel_cle($x['telephone'])) !== '') {
                $index['tel'][$k][] = $ligne;
            }
        }
    }
    $lignes = [];
    if (($k = ltrim(preg_replace('/\D/', '', (string) ($c['compte_distributeur'] ?? '')), '0')) !== '') {
        $lignes = array_merge($lignes, $index['compte'][$k] ?? []);
    }
    if (($k = mb_strtolower(trim((string) ($c['email'] ?? '')))) !== '') {
        $lignes = array_merge($lignes, $index['email'][$k] ?? []);
    }
    foreach (array_filter([$c['tel'] ?? null, ...ma_csv($c['autres_tels'] ?? '')]) as $t) {
        $lignes = array_merge($lignes, $index['tel'][(string) ma_tel_cle($t)] ?? []);
    }
    return [array_values(array_unique(array_filter(array_column($lignes, 0)))), array_values(array_unique(array_filter(array_column($lignes, 1))))];
}

function ma_client_valeurs(array $b): array
{
    $txt = fn($k) => trim(preg_replace('/\s+/u', ' ', (string) ($b[$k] ?? '')));
    $v = ['civilite' => null, 'contact' => null, 'societe' => $txt('societe') ?: null, 'tels' => [], 'email' => null,
        'code_postal' => null, 'departement' => null, 'type_client' => null, 'type_interlocuteur' => null,
        'compte_distributeur' => $txt('compte_distributeur') ?: null, 'machine' => null, 'notes' => trim((string) ($b['notes'] ?? '')) ?: null,
        'tels_illisibles' => []];
    $contact = $txt('contact') ?: trim($txt('prenom') . ' ' . $txt('nom'));
    [$civDite, $contact] = ma_civilite_de($contact);
    $v['contact'] = $contact !== '' ? $contact : null;
    $civ = ma_plat($txt('civilite'));
    $v['civilite'] = in_array(rtrim($civ, '.'), ['m', 'mr', 'monsieur', 'mons'], true) ? 'M'
        : (in_array(rtrim($civ, '.'), ['mme', 'madame', 'mlle', 'mademoiselle', 'mde'], true) ? 'Mme' : $civDite);
    // Portable d'abord : c'est la ligne directe de la personne ; le fixe ou le standard viennent ensuite.
    foreach (['portable', 'tel', 'autres_tels'] as $k) {
        $brut = trim((string) ($b[$k] ?? ''));
        if ($brut === '') {
            continue;
        }
        $liste = ma_tels_liste($brut);
        if (!$liste) {
            $v['tels_illisibles'][] = $brut;
        }
        foreach ($liste as $t) {
            if (!in_array($t, $v['tels'], true)) {
                $v['tels'][] = $t;
            }
        }
    }
    if (preg_match('/[A-Z0-9._%+\'-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', (string) ($b['email'] ?? ''), $m)) {
        $v['email'] = mb_strtolower($m[0]);
    }
    if (preg_match('/\b(\d{4,5})\b/', preg_replace('/(\d)\s+(\d{3})\b/', '$1$2', $txt('code_postal')), $m)) {
        $v['code_postal'] = str_pad($m[1], 5, '0', STR_PAD_LEFT);
        $v['departement'] = ma_departement($v['code_postal']);
    }
    $type = ma_plat($txt('type_client'));
    if (str_contains($type, 'distri') || str_contains($type, 'revendeur')) {
        $v['type_client'] = 'distributeur';
        $v['type_interlocuteur'] = 'distributeur';
    } elseif ($type !== '') {
        $v['type_client'] = 'direct';
    }
    $machine = array_filter(['marque' => $txt('marque'), 'modele' => $txt('modele'), 'numero_serie' => $txt('numero_serie')], fn($x) => $x !== '');
    $v['machine'] = $machine ?: null;
    // Marques qu'il distribue : c'est un distributeur, même si la colonne Type est vide.
    [$v['marques_distribuees'], $v['marque_prioritaire']] = ma_client_marques($b['marques_distribuees'] ?? '', $b['marque_prioritaire'] ?? null);
    if ($v['marques_distribuees'] && !$v['type_client']) {
        $v['type_client'] = 'distributeur';
        $v['type_interlocuteur'] = 'distributeur';
    }
    return $v;
}

/** Même personne ? Faute de nom d'un côté ou de l'autre, oui ; sinon il faut un nom en commun. */
/**
 * Adresse personnelle (prenom.nom@, pnom@, nom@…) plutôt qu'une boîte de société (sav@, contact@, direction@…) :
 * la partie avant @ contient le nom ou le prénom de la personne (3 lettres ou plus), et n'est pas un mot générique.
 */
function ma_email_personnel(?string $email, ?string $contact): bool
{
    $local = preg_replace('/[^a-z0-9]/', '', ma_plat((string) strstr((string) $email, '@', true)));
    if ($local === '' || preg_match('/^(contact|sav|info|infos|accueil|direction|dg|commercial|commerciale|commerce|compta|comptabilite|facturation|service|services'
        . '|serviceclient|atelier|admin|administration|secretariat|bureau|commande|commandes|devis|achat|achats|technique|support|vente|ventes|magasin'
        . '|outillage|agence|hello|bonjour|office|mail|noreply|nepasrepondre|exploitation|maintenance|travaux|logistique|livraison|rh)\d*$/', $local)) {
        return false;
    }
    foreach (preg_split('/[^a-z0-9]+/', ma_plat(ma_civilite_de((string) $contact)[1])) ?: [] as $mot) {
        if (strlen($mot) >= 3 && str_contains($local, $mot)) {
            return true;
        }
    }
    return false;
}

/**
 * Fichier des distributeurs (table « distributeurs » : une ligne par marque et par contact), regroupé par société
 * (même compte, sinon même e-mail) : ceux qui n'ont pas encore de fiche client, pour la liste unique des clients.
 * $fiches : les fiches clients déjà listées (un distributeur qui en a une n'est pas répété).
 */
function ma_distributeurs_fichier(PDO $db, array $fiches): array
{
    $connus = ['compte' => [], 'email' => [], 'tel' => []];
    foreach ($fiches as $f) {
        if (($k = ltrim(preg_replace('/\D/', '', (string) ($f['compte_distributeur'] ?? '')), '0')) !== '') {
            $connus['compte'][$k] = true;
        }
        if (($k = mb_strtolower(trim((string) ($f['email'] ?? '')))) !== '') {
            $connus['email'][$k] = true;
        }
        foreach (array_filter([$f['tel'] ?? null, ...ma_csv($f['autres_tels'] ?? '')]) as $t) {
            $connus['tel'][(string) ma_tel_cle($t)] = true;
        }
    }
    $marques = ma_rep_listes($db)['marques'];
    $codes = [];
    $groupes = [];
    foreach ($db->query('SELECT * FROM distributeurs ORDER BY raison_sociale, id')->fetchAll() as $x) {
        $compte = ltrim(preg_replace('/\D/', '', (string) $x['compte']), '0');
        $email = mb_strtolower(trim((string) $x['email']));
        $tel = (string) ma_tel_cle($x['telephone']);
        $cle = $compte !== '' ? 'c' . $compte : ($email !== '' ? 'e' . $email : ($tel !== '' ? 't' . $tel : 'r' . ma_plat((string) $x['raison_sociale'])));
        if (!isset($groupes[$cle])) {
            $groupes[$cle] = ['fichier' => 1, 'cle' => $cle, 'societe' => trim((string) $x['raison_sociale']) ?: null, 'compte_distributeur' => trim((string) $x['compte']) ?: null,
                'type_client' => 'distributeur', 'nb_demandes' => 0, 'contacts' => [], 'marques_liste' => [], 'vendeurs_liste' => [], 'connu' => false];
        }
        $g = &$groupes[$cle];
        $code = $codes[(string) $x['marque']] ??= ma_rep_marque((string) $x['marque'], null, $marques);
        if ($code !== '' && $code !== 'autre' && !in_array($code, $g['marques_liste'], true)) {
            $g['marques_liste'][] = $code;
        }
        if (($v = trim((string) $x['vendeur'])) !== '' && !in_array($v, $g['vendeurs_liste'], true)) {
            $g['vendeurs_liste'][] = $v;
        }
        $nom = trim(trim((string) $x['prenom']) . ' ' . trim((string) $x['nom']));
        $ct = ['contact' => $nom !== '' ? $nom : null, 'email' => $email !== '' ? $email : null, 'tel' => $tel !== '' ? $tel : null];
        if (($nom !== '' || $email !== '' || $tel !== '') && !in_array($ct, $g['contacts'], true)) {
            $g['contacts'][] = $ct;
        }
        if (($compte !== '' && isset($connus['compte'][$compte])) || ($email !== '' && isset($connus['email'][$email])) || ($tel !== '' && isset($connus['tel'][$tel]))) {
            $g['connu'] = true;
        }
        unset($g);
    }
    $out = [];
    foreach ($groupes as $g) {
        if ($g['connu']) {
            continue;
        }
        $premier = $g['contacts'][0] ?? [];
        unset($g['connu']);
        $out[] = $g + ['contact' => $premier['contact'] ?? null, 'email' => $premier['email'] ?? null, 'tel' => $premier['tel'] ?? null];
    }
    return $out;
}

function ma_client_meme_personne(?string $a, ?string $b): bool
{
    $mots = fn($s) => array_filter(preg_split('/[^a-z0-9]+/', ma_plat(ma_civilite_de($s)[1])) ?: [], fn($x) => strlen($x) >= 3);
    $x = $mots($a);
    $y = $mots($b);
    return !$x || !$y || array_intersect($x, $y);
}

/** La fiche existante de cette personne : par l'un de ses numéros, sinon par son e-mail. */
function ma_client_trouver(PDO $db, array $v): ?array
{
    foreach ($v['tels'] as $t) {
        $f = ma_client_par_tel($db, $t);
        if ($f && ma_client_meme_personne($f['contact'], $v['contact'])) {
            return $f;
        }
    }
    if ($v['email']) {
        $q = $db->prepare('SELECT * FROM rep_clients WHERE lower(email) = ? ORDER BY id');
        $q->execute([$v['email']]);
        foreach ($q->fetchAll() as $f) {
            // Même e-mail (boîte commune d'une société) mais un autre numéro et un autre nom : un collègue.
            $autreNumero = $v['tels'] && $f['tel'] && !array_intersect($v['tels'], [$f['tel'], ...ma_csv($f['autres_tels'] ?? '')]);
            if (ma_client_meme_personne($f['contact'], $v['contact']) && !($autreNumero && (!$f['contact'] || !$v['contact']))) {
                return $f;
            }
        }
    }
    return null;
}

/** Ajoute une machine au parc si elle n'y est pas déjà (même n° de série, sinon même marque et même modèle). */
function ma_client_machine(PDO $db, int $cid, ?array $m, string $source, ?string $codePostal = null): bool
{
    if (!$m) {
        return false;
    }
    $plat = fn($s) => preg_replace('/[^a-z0-9]/', '', ma_plat((string) $s));
    $q = $db->prepare('SELECT * FROM rep_equipements WHERE client_id = ?');
    $q->execute([$cid]);
    foreach ($q->fetchAll() as $e) {
        if (!empty($m['numero_serie']) ? $plat($e['numero_serie']) === $plat($m['numero_serie'])
            : ($plat($e['modele']) === $plat($m['modele'] ?? '') && $plat($e['marque']) === $plat($m['marque'] ?? ''))) {
            return false;
        }
    }
    $now = ma_now();
    ma_inserer($db, 'rep_equipements', ['client_id' => $cid, 'marque' => $m['marque'] ?? null, 'modele' => $m['modele'] ?? null,
        'numero_serie' => $m['numero_serie'] ?? null, 'code_postal' => $codePostal, 'departement' => $codePostal ? ma_departement($codePostal) : null,
        'source' => $source, 'created_at' => $now, 'updated_at' => $now]);
    return true;
}

/** Nouvelle fiche client (saisie ou import) : ce qui est saisi n'est plus écrasé par les demandes suivantes. */
function ma_client_creer(PDO $db, array $v, string $source): int
{
    $now = ma_now();
    $d = ['tel' => $v['tels'][0] ?? null, 'autres_tels' => implode(',', array_slice($v['tels'], 1)) ?: null, 'email' => $v['email'],
        'civilite' => $v['civilite'], 'contact' => $v['contact'], 'societe' => $v['societe'], 'type_client' => $v['type_client'],
        'type_interlocuteur' => $v['type_interlocuteur'], 'code_postal' => $v['code_postal'], 'departement' => $v['departement'],
        'compte_distributeur' => $v['compte_distributeur'], 'notes' => $v['notes'], 'source' => $source,
        'marques_distribuees' => $v['marques_distribuees'] ?? null, 'marque_prioritaire' => $v['marque_prioritaire'] ?? null,
        'nb_demandes' => 0, 'created_at' => $now, 'updated_at' => $now];
    $d['champs_corriges'] = implode(',', array_keys(array_filter(array_intersect_key($d, array_flip(['tel', 'email', 'civilite', 'contact',
        'societe', 'type_client', 'code_postal', 'compte_distributeur', 'marques_distribuees'])), fn($x) => $x !== null && $x !== ''))) ?: null;
    $cid = ma_inserer($db, 'rep_clients', $d);
    ma_client_machine($db, $cid, $v['machine'], $source, $v['code_postal']);
    return $cid;
}

/**
 * Complète une fiche existante avec ce que dit l'import : les champs vides se remplissent, les nouveaux
 * numéros s'ajoutent aux autres numéros. Avec $remplacer, ce qui diffère est remplacé. Rend ce qui a changé.
 */
function ma_client_completer(PDO $db, array $f, array $v, bool $remplacer, string $source): array
{
    $maj = [];
    $noms = ['civilite' => 'civilité', 'contact' => 'nom', 'societe' => 'société', 'email' => 'e-mail', 'code_postal' => 'code postal',
        'type_client' => 'type', 'compte_distributeur' => 'compte', 'marques_distribuees' => 'marques distribuées', 'marque_prioritaire' => 'marque prioritaire'];
    foreach (array_keys($noms) as $k) {
        $n = $v[$k] ?? null;
        if ($n !== null && $n !== '' && (trim((string) $f[$k]) === '' || ($remplacer && (string) $f[$k] !== (string) $n))) {
            $maj[$k] = $n;
        }
    }
    if (isset($maj['code_postal'])) {
        $maj['departement'] = $v['departement'];
    }
    if (isset($maj['type_client'])) {
        $maj['type_interlocuteur'] = $v['type_interlocuteur'] ?? ($f['type_interlocuteur'] === 'distributeur' ? null : $f['type_interlocuteur']);
    }
    $connus = array_values(array_filter([$f['tel'], ...ma_csv($f['autres_tels'] ?? '')]));
    $nouveaux = array_values(array_diff($v['tels'], $connus));
    if ($nouveaux) {
        if (!$f['tel']) {
            $maj['tel'] = array_shift($nouveaux);
        }
        if ($nouveaux) {
            $maj['autres_tels'] = implode(',', array_merge(ma_csv($f['autres_tels'] ?? ''), $nouveaux));
        }
    }
    if ($v['notes'] && !str_contains(ma_plat((string) $f['notes']), ma_plat($v['notes']))) {
        $maj['notes'] = trim(trim((string) $f['notes']) . "\n" . $v['notes']);
    }
    $machine = ma_client_machine($db, (int) $f['id'], $v['machine'], $source, $v['code_postal'] ?? $f['code_postal']);
    $change = array_values(array_unique(array_map(fn($k) => $noms[$k] ?? ['tel' => 'téléphone', 'autres_tels' => 'autres numéros', 'notes' => 'note'][$k] ?? null,
        array_keys($maj))));
    $change = array_values(array_filter($change));
    if ($machine) {
        $change[] = 'machine';
    }
    if ($maj) {
        $corr = ma_csv($f['champs_corriges'] ?? '');
        foreach (array_keys($maj) as $k) {
            if (isset($noms[$k]) || $k === 'tel') {
                $corr[] = $k;
            }
        }
        $maj['champs_corriges'] = implode(',', array_unique($corr));
        $maj['updated_at'] = ma_now();
        $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($maj)));
        $db->prepare("UPDATE rep_clients SET $sets WHERE id = ?")->execute([...array_values($maj), (int) $f['id']]);
    }
    return $change;
}

/** Colonne d'un fichier importé → champ de la fiche (« Tél. portable » → portable, « N° de série » → numero_serie…). */
function ma_client_import_champ(string $entete): ?string
{
    $k = preg_replace('/[^a-z0-9]/', '', ma_plat($entete));
    // Marques d'un distributeur (« Marques distribuées », « Marque prioritaire ») : pas la marque de sa machine.
    if (preg_match('/^(marques?)?(prioritaire|principale|prio)(marques?)?$|^marques?(prioritaire|principale|prio)/', $k)) {
        return 'marque_prioritaire';
    }
    if ($k === 'marques' || preg_match('/distribu|vendue|representee|marquesdu?distrib/', $k) && str_contains($k, 'marque')) {
        return 'marques_distribuees';
    }
    $exact = [
        'civilite' => ['civilite', 'civ', 'titre', 'genre', 'monsieurmadame', 'mmemr'],
        'prenom' => ['prenom', 'firstname', 'prenomducontact'],
        'nom' => ['nom', 'lastname', 'nomdefamille', 'patronyme'],
        'contact' => ['contact', 'nomprenom', 'prenomnom', 'nomcomplet', 'interlocuteur', 'personne', 'nomducontact', 'name', 'fullname', 'contactnom'],
        'societe' => ['societe', 'entreprise', 'raisonsociale', 'client', 'nomclient', 'company', 'etablissement', 'organisation', 'nomdelasociete',
            'nomsociete', 'clientsociete', 'denomination', 'nomentreprise'],
        'tel' => ['telephone', 'tel', 'telfixe', 'fixe', 'telephonefixe', 'standard', 'phone', 'numero', 'numerodetelephone', 'ntel', 'notel',
            'ntelephone', 'teltravail', 'telbureau', 'telephone1', 'tel1', 'telephonebureau', 'telephonestandard'],
        'portable' => ['portable', 'mobile', 'telportable', 'telmobile', 'gsm', 'telephoneportable', 'telephonemobile', 'cellulaire', 'port', 'mobilephone'],
        'autres_tels' => ['autrestelephones', 'autrestel', 'autresnumeros', 'autrenumero', 'tel2', 'telephone2', 'autretel', 'autretelephone', 'tel3', 'telephone3'],
        'email' => ['email', 'mail', 'courriel', 'adressemail', 'adresseemail', 'emailcontact', 'adressemel', 'mel', 'adresseelectronique', 'mailcontact'],
        'code_postal' => ['codepostal', 'cp', 'zip', 'postal', 'zipcode', 'codepostaldusite'],
        'type_client' => ['type', 'typeclient', 'typedeclient', 'categorie', 'profil', 'typedecontact', 'typecontact'],
        'compte_distributeur' => ['compte', 'comptedistributeur', 'ncompte', 'numerocompte', 'numerodecompte', 'codeclient', 'numeroclient', 'nclient', 'refclient'],
        'marque' => ['marque', 'marquemachine', 'fabricant', 'constructeur', 'marquecompresseur'],
        'modele' => ['modele', 'modelemachine', 'machine', 'materiel', 'equipement', 'modelecompresseur'],
        'numero_serie' => ['numerodeserie', 'nserie', 'ndeserie', 'serie', 'sn', 'numeroserie', 'noserie', 'serialnumber', 'nodeserie'],
        'notes' => ['notes', 'note', 'commentaire', 'commentaires', 'remarque', 'remarques', 'observation', 'observations', 'info', 'infos', 'informations'],
    ];
    foreach ($exact as $champ => $mots) {
        if (in_array($k, $mots, true)) {
            return $champ;
        }
    }
    $contient = ['portable' => ['portable', 'mobile', 'gsm'], 'email' => ['mail', 'courriel'], 'code_postal' => ['codepostal'],
        'societe' => ['societe', 'entreprise', 'raisonsociale'], 'numero_serie' => ['serie'], 'modele' => ['modele'], 'marque' => ['marque'],
        'civilite' => ['civilit'], 'compte_distributeur' => ['compte'], 'notes' => ['comment', 'remarq'], 'tel' => ['telephone', 'tel'],
        'contact' => ['contact', 'interlocuteur'], 'prenom' => ['prenom']];
    foreach ($contient as $champ => $mots) {
        foreach ($mots as $m) {
            if (str_contains($k, $m) && !($champ === 'tel' && $m === 'tel' && !str_starts_with($k, 'tel'))) {
                return $champ;
            }
        }
    }
    return null;
}

/** Les lignes d'un fichier CSV (séparateur ; , ou tabulation, UTF-8 ou Windows) ou Excel (.xlsx, première feuille). */
function ma_client_import_lire(string $contenu): array
{
    $lignes = [];
    if (str_starts_with($contenu, "PK\x03\x04")) {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Le serveur ne sait pas ouvrir les fichiers Excel : enregistrez la liste en CSV (Fichier › Enregistrer sous › CSV) et recommencez.');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($tmp, $contenu);
        $zip = new ZipArchive();
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            throw new RuntimeException('Fichier Excel illisible : enregistrez-le en CSV et recommencez.');
        }
        $lire = function (string $nom) use ($zip): ?SimpleXMLElement {
            $st = $zip->statName($nom);
            if (!$st || $st['size'] > 60 * 1024 * 1024) {
                return null;
            }
            $x = $zip->getFromName($nom);
            return $x === false ? null : (simplexml_load_string($x, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT) ?: null);
        };
        $partages = [];
        if ($sx = $lire('xl/sharedStrings.xml')) {
            foreach ($sx->si as $si) {
                $t = isset($si->t) ? (string) $si->t : '';
                foreach ($si->r as $r) {
                    $t .= (string) $r->t;
                }
                $partages[] = $t;
            }
        }
        // Première feuille du classeur (pas forcément « sheet1.xml »).
        $feuille = 'xl/worksheets/sheet1.xml';
        if (($wb = $lire('xl/workbook.xml')) && ($rels = $lire('xl/_rels/workbook.xml.rels'))) {
            $rid = null;
            foreach ($wb->sheets->sheet ?? [] as $s) {
                $rid = (string) ($s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '');
                break;
            }
            foreach ($rels->Relationship as $r) {
                if ($rid && (string) $r['Id'] === $rid) {
                    $cible = (string) $r['Target'];
                    $feuille = str_starts_with($cible, '/') ? ltrim($cible, '/') : 'xl/' . $cible;
                }
            }
        }
        $sx = $lire($feuille);
        $zip->close();
        @unlink($tmp);
        if (!$sx) {
            throw new RuntimeException('Feuille Excel introuvable : enregistrez la liste en CSV et recommencez.');
        }
        foreach ($sx->sheetData->row ?? [] as $row) {
            $l = [];
            $i = 0;
            foreach ($row->c as $c) {
                if (preg_match('/^([A-Z]+)/', (string) $c['r'], $m)) {
                    $i = 0;
                    foreach (str_split($m[1]) as $ch) {
                        $i = $i * 26 + ord($ch) - 64;
                    }
                    $i--;
                }
                $t = (string) $c['t'];
                if ($t === 's') {
                    $val = $partages[(int) $c->v] ?? '';
                } elseif ($t === 'inlineStr') {
                    $val = (string) ($c->is->t ?? '');
                    foreach ($c->is->r ?? [] as $r) {
                        $val .= (string) $r->t;
                    }
                } else {
                    $val = (string) $c->v;
                }
                $l[$i++] = $val;
            }
            if ($l) {
                $lignes[] = array_map(fn($k) => $l[$k] ?? '', range(0, max(array_keys($l))));
            }
        }
        return $lignes;
    }
    $t = $contenu;
    if (str_starts_with($t, "\xEF\xBB\xBF")) {
        $t = substr($t, 3);
    } elseif (str_starts_with($t, "\xFF\xFE") || str_starts_with($t, "\xFE\xFF")) {
        $t = mb_convert_encoding(substr($t, 2), 'UTF-8', str_starts_with($t, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
    }
    if (!mb_check_encoding($t, 'UTF-8')) {
        $t = mb_convert_encoding($t, 'UTF-8', 'Windows-1252');
    }
    $premiere = strtok($t, "\r\n") ?: '';
    $comptes = ["\t" => substr_count($premiere, "\t"), ';' => substr_count($premiere, ';'), ',' => substr_count($premiere, ',')];
    arsort($comptes);
    $sep = reset($comptes) > 0 ? array_key_first($comptes) : ';';
    $f = fopen('php://temp', 'r+');
    fwrite($f, $t);
    rewind($f);
    while (($l = fgetcsv($f, 0, $sep, '"', '')) !== false) {
        $lignes[] = array_map(fn($x) => (string) $x, $l);
    }
    fclose($f);
    return $lignes;
}

/**
 * Import d'une liste de clients. Sans $confirmer, rien n'est enregistré : on rend ce qui se passerait, ligne
 * par ligne (nouvelle fiche, fiche complétée, déjà à jour, ligne ignorée). Tout se joue dans une transaction,
 * annulée pour l'aperçu : l'aperçu est exactement ce que fera l'import.
 */
function ma_client_import(PDO $db, string $contenu, bool $confirmer, bool $remplacer = false): array
{
    $lignes = ma_client_import_lire($contenu);
    // La ligne des titres : la première qui n'est pas vide.
    $n = 0;
    while ($n < count($lignes) && !array_filter($lignes[$n], fn($x) => trim($x) !== '')) {
        $n++;
    }
    $entetes = $lignes[$n] ?? [];
    $colonnes = [];
    $reconnues = [];
    $ignorees = [];
    foreach ($entetes as $i => $e) {
        if (trim($e) === '') {
            continue;
        }
        $champ = ma_client_import_champ($e);
        // Deux colonnes « Téléphone » : la seconde va dans les autres numéros.
        if ($champ === 'tel' && in_array('tel', $colonnes, true)) {
            $champ = 'autres_tels';
        }
        if ($champ) {
            $colonnes[$i] = $champ;
            $reconnues[] = ['colonne' => trim($e), 'champ' => $champ];
        } else {
            $ignorees[] = trim($e);
        }
    }
    if (!array_intersect($colonnes, ['tel', 'portable', 'autres_tels', 'email'])) {
        throw new RuntimeException($colonnes
            ? 'Il faut au moins une colonne « Téléphone », « Portable » ou « E-mail » : c\'est à cela que Claire reconnaît le client.'
            : 'La première ligne doit donner les titres des colonnes (Société, Contact, Téléphone, E-mail…). Partez du modèle à télécharger.');
    }
    $donnees = array_slice($lignes, $n + 1, null, true);
    if (count($donnees) > 5000) {
        throw new RuntimeException('Plus de 5 000 lignes : découpez le fichier en plusieurs parties.');
    }
    $res = [];
    $creees = [];
    $db->beginTransaction();
    try {
        foreach ($donnees as $idx => $l) {
            if (!array_filter($l, fn($x) => trim((string) $x) !== '')) {
                continue;
            }
            $b = [];
            foreach ($colonnes as $i => $champ) {
                $val = trim((string) ($l[$i] ?? ''));
                if ($val === '') {
                    continue;
                }
                $b[$champ] = isset($b[$champ]) ? $b[$champ] . (in_array($champ, ['notes'], true) ? "\n" : ' / ') . $val : $val;
            }
            $v = ma_client_valeurs($b);
            $nom = trim(implode(' — ', array_filter([$v['contact'], $v['societe']])));
            $ligne = ['ligne' => $idx + 1, 'nom' => $nom ?: null, 'tel' => $v['tels'][0] ?? null, 'autres_tels' => array_slice($v['tels'], 1),
                'email' => $v['email']];
            if (!$v['tels'] && !$v['email']) {
                $res[] = $ligne + ['action' => 'ignoree', 'detail' => $v['tels_illisibles']
                    ? 'Numéro illisible : « ' . implode(' / ', $v['tels_illisibles']) . ' »'
                    : 'Ni téléphone ni e-mail : Claire ne pourrait pas le reconnaître'];
                continue;
            }
            $f = ma_client_trouver($db, $v);
            if (!$f) {
                $cid = ma_client_creer($db, $v, 'import');
                $creees[$cid] = $idx + 1;
                $res[] = $ligne + ['action' => 'creee', 'client_id' => $cid, 'detail' => $v['machine'] ? 'avec sa machine' : null];
                continue;
            }
            $change = ma_client_completer($db, $f, $v, $remplacer, 'import');
            $deja = isset($creees[(int) $f['id']]) ? 'même personne que la ligne ' . $creees[(int) $f['id']]
                : 'fiche « ' . (trim(implode(' — ', array_filter([$f['contact'], $f['societe']]))) ?: ma_tel_lisible($f['tel']) ?: $f['email']) . ' »';
            $res[] = $ligne + ['action' => $change ? 'completee' : 'identique', 'client_id' => (int) $f['id'],
                'detail' => $deja . ($change ? ' : ' . implode(', ', $change) . ' ajouté' . (count($change) > 1 ? 's' : '') : ', rien de nouveau')];
        }
        $confirmer ? $db->commit() : $db->rollBack();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    $compte = fn($a) => count(array_filter($res, fn($r) => $r['action'] === $a));
    return ['confirme' => $confirmer, 'colonnes' => $reconnues, 'ignorees' => $ignorees, 'lignes' => $res,
        'creees' => $compte('creee'), 'completees' => $compte('completee'), 'identiques' => $compte('identique'), 'ignorees_lignes' => $compte('ignoree')];
}

/**
 * Comment saluer la personne : « Monsieur Mortier », « Madame Leroy » quand la civilité est connue
 * (fiche client), sinon prénom et nom tels qu'enregistrés. Null quand on ne connaît pas son nom.
 */
function ma_salutation(?string $contact, ?string $civilite): ?string
{
    [$civDite, $contact] = ma_civilite_de($contact);
    if ($contact === '' || !preg_match('/\p{L}/u', $contact)) {
        return null;
    }
    // La civilité écrite devant le nom (« Madame de Costert ») l'emporte : c'est la correction la plus explicite.
    $civ = ['M' => 'Monsieur', 'MME' => 'Madame'][strtoupper(trim((string) ($civDite ?: $civilite)))] ?? null;
    if (!$civ) {
        return $contact;
    }
    $mots = explode(' ', $contact);
    // Un seul mot, ou un nom à particule sans prénom (« De Costert », « d'Artois », « Van Damme ») : tout est le nom.
    $particule = in_array(ma_plat($mots[0]), ['de', 'du', 'des', 'le', 'la', 'van', 'von', 'di', 'da', 'del', 'della', 'dos'], true)
        || preg_match('/^d[\'’]\p{L}/iu', $mots[0]);
    if (count($mots) === 1 || $particule) {
        return $civ . ' ' . $contact;
    }
    // Nom écrit en capitales (« MORTIER Cyril ») : c'est lui. Sinon, tout ce qui suit le prénom.
    $caps = array_values(array_filter($mots, fn($m) => mb_strlen($m) > 1 && $m === mb_strtoupper($m) && preg_match('/\p{L}/u', $m)));
    $nom = $caps && count($caps) < count($mots) ? implode(' ', $caps) : implode(' ', array_slice($mots, 1));
    $nom = $nom === mb_strtoupper($nom) ? mb_convert_case(mb_strtolower($nom), MB_CASE_TITLE) : $nom;
    return $civ . ' ' . $nom;
}

/** Règles de diction et de politesse rappelées à Claire à chaque appel. $civilite : M, Mme ou null (inconnue). */
function ma_claire_regles(?string $civilite): string
{
    $civ = ['M' => 'Monsieur', 'MME' => 'Madame'][strtoupper(trim((string) $civilite))] ?? null;
    return ($civ ? 'Civilité de la fiche : ' . $civ . '.' : 'Civilité inconnue : ne dites ni Monsieur ni Madame tant que la personne ne l\'a pas dit elle-même ; ne la devinez jamais à la voix.')
        . ' Marque de la machine : demandez-la toujours si elle n\'est pas dite (c\'est elle qui décide quelle équipe reçoit la demande) ;'
        . ' s\'il ne la connaît pas, demandez ce qui est écrit sur la machine (logo, plaque signalétique) ou son modèle.'
        . ' Numéros de série, références et numéros de pièce : dites-les naturellement. Quand le client en donne un, relisez-le-lui toujours'
        . ' pour confirmation avant de le noter ; s\'il corrige, ou au moindre doute sur ce que vous avez compris (lettres, zéros, nombre de'
        . ' chiffres), demandez-lui gentiment de le redire lentement, par petits groupes, puis relisez-le à nouveau.';
}

/**
 * « Monsieur Mortier », « Mme Sophie Leroy » : la civilité dite par la personne (ou notée par Claire)
 * devant son nom. Rend [M|Mme|null, nom sans la civilité].
 */
function ma_civilite_de(?string $contact): array
{
    $contact = trim(preg_replace('/\s+/u', ' ', (string) $contact));
    if (preg_match('/^(monsieur|mr\.?|m\.)\s+(.+)$/iu', $contact, $m)) {
        return ['M', trim($m[2])];
    }
    if (preg_match('/^(madame|mme\.?|mlle\.?|mademoiselle)\s+(.+)$/iu', $contact, $m)) {
        return ['Mme', trim($m[2])];
    }
    return [null, $contact];
}

/** « Bonjour Monsieur Mortier, » dans les messages au client (fiche client si elle existe). */
function ma_rep_bonjour(PDO $db, array $dem): string
{
    $civ = null;
    if (ma_param($db, 'rep_accueil_nom', '0') !== '1') {
        return 'Bonjour' . (trim((string) ($dem['contact'] ?? '')) !== '' ? ' ' . trim((string) $dem['contact']) : '') . ',';
    }
    if (!empty($dem['client_id'])) {
        $q = $db->prepare('SELECT civilite, contact FROM rep_clients WHERE id = ?');
        $q->execute([(int) $dem['client_id']]);
        $c = $q->fetch();
        // La civilité ne vaut que si c'est bien la même personne que sur la fiche.
        $nom = fn($x) => mb_strtolower(ma_civilite_de($x)[1]);
        $a = $c ? $nom($c['contact']) : '';
        $b = $nom($dem['contact'] ?? '');
        if ($c && $a !== '' && $b !== '' && ($a === $b || str_ends_with($a, ' ' . $b) || str_ends_with($b, ' ' . $a))) {
            $civ = $c['civilite'];
        }
    }
    $s = ma_salutation($dem['contact'] ?? null, $civ);
    return 'Bonjour' . ($s ? ' ' . $s : '') . ',';
}

/** Numéro de portable (06, 07) : une seule personne derrière, on peut la saluer par son nom d'emblée. */
function ma_tel_portable(?string $tel): bool
{
    return (bool) preg_match('/^33[67]\d{8}$/', (string) ma_tel_cle($tel));
}

/** Libellé de fidélité : choisi par l'équipe, sinon déduit du nombre de demandes. */
function ma_client_fidelite(array $c): string
{
    $s = ma_plat($c['statut_client'] ?? '');
    if ($s !== '') {
        return $s;
    }
    return ((int) ($c['nb_demandes'] ?? 0)) >= 3 ? 'fidele' : (((int) ($c['nb_demandes'] ?? 0)) >= 2 ? 'recurrent' : 'nouveau');
}

/**
 * Qui appelle ? Cherche le numéro (ou l'e-mail) dans la base clients, puis dans les appels passés, les
 * distributeurs et les devis. Rend ce qu'il faut à Claire pour accueillir la personne par son nom et ne
 * pas redemander ce qu'on sait déjà. Jamais de coordonnée d'un collaborateur.
 */
function ma_client_reconnaitre(PDO $db, ?string $tel, ?string $email = null): array
{
    $tel = ma_tel_cle($tel);
    $email = str_contains((string) $email, '@') ? mb_strtolower(trim((string) $email)) : null;
    $out = ['connu' => false, 'tel' => $tel];
    $c = $tel ? ma_client_par_tel($db, $tel, 'recent') : null;
    $parEmail = false;
    if (!$c && $email) {
        $q = $db->prepare('SELECT * FROM rep_clients WHERE lower(email) = ? ORDER BY derniere_demande DESC LIMIT 1');
        $q->execute([$email]);
        $c = $q->fetch() ?: null;
        $parEmail = (bool) $c;
    }
    // Distributeur de l'annuaire : reconnu même s'il n'a jamais appelé.
    $distri = null;
    $tous = $db->query("SELECT * FROM distributeurs WHERE (telephone IS NOT NULL AND telephone != '') OR (email IS NOT NULL AND email != '')")->fetchAll();
    foreach ($tous as $x) {
        if (($tel && ma_tel_cle($x['telephone']) === $tel) || ($email && mb_strtolower(trim((string) $x['email'])) === $email)) {
            $distri = $x;
            break;
        }
    }
    $fiche = null;
    if (!$c && $tel) {
        $q = $db->prepare('SELECT * FROM rep_fiches WHERE tel_norm = ? ORDER BY created_at DESC LIMIT 1');
        $q->execute([$tel]);
        $fiche = $q->fetch() ?: null;
    }
    if (!$c && !$distri && !$fiche) {
        // Numéro inconnu : il est peut-être client sous un autre numéro. Son e-mail permet de le retrouver en cours d'appel.
        $out['contexte'] = 'Appelant inconnu : première prise de contact. Recueillez toutes les informations. '
            . ($email ? 'Cet e-mail ne correspond à aucun client connu : continuez normalement. '
                : 'Quand il vous a donné son e-mail (épelé et confirmé), appelez de nouveau l\'outil identifier_client avec le seul paramètre email :'
                . ' s\'il est déjà client, l\'outil vous dira ce que l\'on sait de lui et vous ne lui redemanderez pas ce qui est connu. ')
            . ma_claire_regles(null);
        return $out;
    }
    $out['connu'] = true;
    $out['client_id'] = $c ? (int) $c['id'] : null;
    $out['contact'] = $c['contact'] ?? ($fiche['contact'] ?? ($distri ? trim(($distri['prenom'] ?? '') . ' ' . ($distri['nom'] ?? '')) : null));
    $out['societe'] = $c['societe'] ?? ($fiche['societe'] ?? ($distri['raison_sociale'] ?? null));
    $out['type_interlocuteur'] = $distri ? 'distributeur' : ($c['type_interlocuteur'] ?? ($c && $c['type_client'] === 'distributeur' ? 'distributeur' : null));
    $out['email'] = $c['email'] ?? ($fiche['email'] ?? ($distri['email'] ?? null));
    $out['code_postal'] = $c['code_postal'] ?? ($fiche['code_postal'] ?? null);
    $out['departement'] = $c['departement'] ?? ($fiche['departement'] ?? null);
    $out['marque'] = $c['marque'] ?? ($fiche['marque'] ?? ($distri['marque'] ?? null));
    $out['modele'] = $c['modele'] ?? ($fiche['modele'] ?? null);
    $out['numero_serie'] = $c['numero_serie'] ?? null;
    $out['compte_distributeur'] = $distri['compte'] ?? ($c['compte_distributeur'] ?? null);
    // Marques qu'il distribue : celles de sa fiche, sinon celles de la liste des distributeurs.
    $out['marques_distribuees'] = $c['marques_distribuees'] ?? null;
    $out['marque_prioritaire'] = $c['marque_prioritaire'] ?? null;
    if (!$out['marques_distribuees'] && ($c || $distri)) {
        [$ml] = ma_client_liste_distributeurs($db, $c ?: ['compte_distributeur' => $distri['compte'] ?? null, 'email' => $distri['email'] ?? null,
            'tel' => $distri['telephone'] ?? null]);
        [$out['marques_distribuees'], $out['marque_prioritaire']] = $ml ? ma_client_marques($ml) : [null, null];
    }
    $out['nb_demandes'] = (int) ($c['nb_demandes'] ?? 0);
    $out['fidelite'] = $c ? ma_client_fidelite($c) : ($distri ? 'distributeur' : 'nouveau');
    $out['notes'] = $c['notes'] ?? null;
    $out['civilite'] = $c['civilite'] ?? null;
    $out['salutation'] = ma_salutation($out['contact'], $out['civilite']);
    // Portable : une seule personne, on la salue par son nom. Ligne fixe (standard d'une société) :
    // c'est peut-être un collègue, on vérifie d'abord à qui on parle.
    $out['portable'] = ma_tel_portable($tel);
    $deSociete = $out['societe'] && ma_plat($out['societe']) !== ma_plat($out['contact']) ? ', de la société ' . $out['societe'] : '';
    $out['accueil'] = $out['salutation']
        ? ($out['portable'] || !$tel ? 'Bonjour ' . $out['salutation'] . $deSociete . '.' : 'Bonjour, je suis bien avec ' . $out['salutation'] . $deSociete . ' ?')
        : ($out['societe'] ? 'Bonjour, vous appelez bien de la part de ' . $out['societe'] . ' ?' : null);
    // Accueil du tout premier message (VAPI « assistant-request ») : toujours prêt, quel que soit rep_accueil_nom.
    $out['accueil_appel'] = $out['accueil'];
    // Retrouvé par son e-mail en cours d'appel, depuis un numéro qui n'est pas sur sa fiche : il a déjà été salué.
    // Adresse de société (sav@, contact@…) : peut-être un collègue, on ne suppose pas qui parle.
    $autreNumero = $parEmail && $tel && !in_array($tel, array_filter([$c['tel'], ...ma_csv($c['autres_tels'] ?? '')]), true);
    $emailCommun = $autreNumero && !ma_email_personnel($email, $c['contact']);
    if ($parEmail) {
        $out['accueil'] = null;
    }
    // Dernière demande, et celle qui serait encore ouverte : Claire peut dire où elle en est.
    $ouverte = null;
    $derniere = null;
    if ($c) {
        $q = $db->prepare("SELECT * FROM rep_demandes WHERE client_id = ? ORDER BY created_at DESC LIMIT 5");
        $q->execute([$c['id']]);
        $dems = $q->fetchAll();
        $derniere = $dems[0] ?? null;
        foreach ($dems as $x) {
            if ($x['statut'] !== 'traite') {
                $ouverte = $x;
                break;
            }
        }
    }
    $resume = function (?array $x): ?array {
        if (!$x) {
            return null;
        }
        [$materiel, $sujet] = ma_rep_objet_client($x);
        return ['id' => (int) $x['id'], 'date' => ma_date_fr($x['created_at'], false), 'service' => $x['service'], 'objet' => trim($materiel . ($materiel && $sujet ? ' — ' : '') . $sujet),
            'statut' => ['a_traiter' => 'pas encore prise en charge', 'en_cours' => 'prise en charge' . ($x['pris_at'] ? ' ' . ma_date_parlee($x['pris_at']) : ''),
                'traite' => 'traitée' . ($x['traite_at'] ? ' ' . ma_date_parlee($x['traite_at']) : '')][$x['statut']] ?? $x['statut'],
            'pris_par' => $x['pris_par'] ?: null, 'rappel_prevu' => $x['rappel_prevu'] ? ma_date_parlee($x['rappel_prevu']) : null,
            'rappel_depasse' => $x['rappel_prevu'] && $x['statut'] !== 'traite' && strtotime((string) $x['rappel_prevu']) < time(),
            'traite_at' => $x['traite_at'], 'nb_relances' => (int) ($x['nb_relances'] ?? 0)];
    };
    $out['derniere_demande'] = $resume($derniere);
    $out['demande_ouverte'] = $resume($ouverte);
    // Phrase prête à l'emploi pour Claire. L'identité se confirme au premier contact ; le matériel et le site
    // dépendent du sujet de l'appel : un distributeur ou un client équipé a plusieurs machines.
    $jours = (int) (ma_param($db, 'rep_reco_jours', '30') ?: 30);
    $recente = $derniere && strtotime((string) $derniere['created_at']) >= time() - $jours * 86400;
    $ilya = function (?string $dt): string {
        $j = $dt ? (int) floor((time() - strtotime($dt)) / 86400) : 0;
        return $j <= 0 ? "aujourd'hui" : ($j === 1 ? 'hier' : ($j < 60 ? "il y a $j jours" : 'il y a ' . (int) round($j / 30) . ' mois'));
    };
    $distributeur = $out['type_interlocuteur'] === 'distributeur';
    $p = [];
    $p[] = 'Appelant connu' . ($out['contact'] ? ' : ' . $out['contact'] : '') . ($out['societe'] ? ', ' . $out['societe'] : '')
        . ($distributeur ? ' (distributeur' . ($out['compte_distributeur'] ? ', compte ' . $out['compte_distributeur'] : '')
            . ($out['marques_distribuees'] ? ', marques : ' . ma_client_marques_libelle($out['marques_distribuees'], $out['marque_prioritaire']) : '') . ')' : '') . '.';
    // Accueil « Bonjour Monsieur Mortier » sobre (sans fidélité) : activé par le paramètre rep_accueil_nom.
    $accueilNom = ma_param($db, 'rep_accueil_nom', '0') === '1';
    if (!$accueilNom) {
        $out['accueil'] = null;
    }
    if (!$accueilNom && $out['nb_demandes'] > 0) {
        $p[] = $out['nb_demandes'] . ' demande' . ($out['nb_demandes'] > 1 ? 's' : '') . ' déjà enregistrée' . ($out['nb_demandes'] > 1 ? 's' : '')
            . ($out['fidelite'] === 'fidele' || $out['fidelite'] === 'vip' ? ' : client fidèle, à remercier de sa confiance' : '') . '.';
    }
    if ($accueilNom && $out['accueil']) {
        $p[] = 'Salutation : « ' . $out['accueil'] . ' » (si le premier message l\'a déjà saluée par son nom, ne la resaluez pas).'
            . ' Sobre et professionnel : ni remerciement pour sa fidélité, ni nombre d\'appels, ni « je vous reconnais ».'
            . ' Puis demandez simplement ce qui l\'amène.'
            . ' Si ce n\'est pas cette personne, excusez-vous brièvement et demandez son nom.';
    }
    // Identité déjà validée une fois (récapitulatif WhatsApp validé, fiche saisie, corrigée ou importée par
    // l'équipe), avec prénom + nom et e-mail : on ne la refait pas confirmer à chaque appel. Le client
    // reçoit son récapitulatif sur WhatsApp et peut y corriger ce qui a changé.
    $out['identite_validee'] = false;
    if ($c && $out['email'] && count(preg_split('/\s+/u', trim((string) ma_civilite_de($c['contact'])[1]))) >= 2) {
        $q = $db->prepare("SELECT 1 FROM rep_demandes WHERE client_id = ? AND source = 'whatsapp_qualifie' LIMIT 1");
        $q->execute([$c['id']]);
        $out['identite_validee'] = (bool) $q->fetchColumn() || trim((string) ($c['champs_corriges'] ?? '')) !== ''
            || in_array($c['source'] ?? '', ['manuel', 'import'], true);
    }
    $ident = array_filter(['nom et société' => (bool) ($out['contact'] || $out['societe']), 'e-mail ' . $out['email'] => (bool) $out['email'],
        'distributeur' => $distributeur]);
    if ($distributeur && $out['marques_distribuees']) {
        $lm = ma_csv($out['marques_distribuees']);
        $libM = ma_client_marques_libelle($out['marques_distribuees'], $out['marque_prioritaire']);
        $p[] = count($lm) > 1
            ? 'Il distribue plusieurs marques (' . $libM . ') : demandez pour quelle marque est sa demande.'
            : 'Il distribue ' . $libM . ' : si la marque n\'est pas dite, faites-lui confirmer que sa demande concerne ' . $libM . '.';
    }
    if ($autreNumero) {
        $p[] = $emailCommun
            ? 'Retrouvé par l\'adresse e-mail de sa société (' . $email . '), qui peut être partagée : ne supposez pas que vous parlez à '
                . ($out['contact'] ?: 'cette personne') . ', demandez-lui son nom. Société, site et matériel connus : faites-les confirmer.'
            : 'Retrouvé par son e-mail personnel : c\'est bien ' . ($out['contact'] ?: 'ce client') . ', qui appelle d\'un autre numéro que celui de sa fiche.'
                . ' Ne le resaluez pas.';
    }
    if ($emailCommun) {
        $out['identite_validee'] = false;
    } elseif ($out['identite_validee'] && ($out['portable'] || $autreNumero)) {
        $p[] = 'Identité déjà validée (nom, société, e-mail ' . $out['email'] . ') : ne la redemandez pas et ne la faites pas confirmer.'
            . ' Reprenez ces informations telles quelles dans la demande. S\'il signale de lui-même un changement, notez-le ;'
            . ' sinon il pourra corriger sur le récapitulatif WhatsApp.';
    } elseif ($out['identite_validee']) {
        $p[] = 'Identité déjà validée pour ' . $out['contact'] . '. Ligne fixe, un collègue peut appeler du même numéro :'
            . ' demandez seulement si vous parlez bien à ' . $out['contact'] . '. Si oui, ne redemandez et ne faites confirmer'
            . ' ni la société ni l\'e-mail ; sinon, demandez le nom de la personne.';
    } elseif ($ident) {
        $p[] = 'Identité à faire confirmer, sans la redemander : ' . implode(', ', array_keys($ident)) . '.';
    }
    // Parc machines (les plus récemment citées d'abord) : à proposer, jamais à supposer.
    $materiels = [];
    if ($c) {
        $q = $db->prepare('SELECT * FROM rep_equipements WHERE client_id = ? AND actif = 1 ORDER BY COALESCE(derniere_demande, created_at) DESC LIMIT 5');
        $q->execute([$c['id']]);
        foreach ($q->fetchAll() as $x) {
            $m = trim(implode(' ', array_filter([$x['marque'], $x['modele']])));
            $site = $x['code_postal'] ?: ($x['departement'] ? 'dpt ' . $x['departement'] : '');
            $materiels[] = ($m ?: 'machine') . ($x['numero_serie'] ? ' n° ' . $x['numero_serie'] : '') . ($site ? ' (site ' . $site . ')' : '');
        }
    }
    $out['materiels'] = array_values($materiels);
    $p[] = 'Nous sommes ' . ma_date_parlee(ma_now(), true) . '.';
    if ($out['demande_ouverte']) {
        $o = $out['demande_ouverte'];
        $p[] = 'Demande encore ouverte n° ' . $o['id'] . ' du ' . $o['date'] . ($o['objet'] ? ' (' . $o['objet'] . ')' : '') . ' : ' . $o['statut']
            . ($o['pris_par'] ? ', suivie par ' . $o['pris_par'] : '') . '.'
            . ($o['rappel_prevu'] ? ($o['rappel_depasse']
                ? ' Le rappel était prévu ' . $o['rappel_prevu'] . ' et n\'a pas encore eu lieu : excusez-vous du retard.'
                : ' Rappel prévu ' . $o['rappel_prevu'] . ' : dites-le au client.') : '')
            . ($o['nb_relances'] ? ' Le client a déjà relancé ' . $o['nb_relances'] . ' fois.' : '')
            . ' Demandez si l\'appel concerne cette demande. Si oui : confirmez-lui qu\'elle est toujours ouverte, dites où elle en est, dites que vous relancez l\'équipe,'
            . ' faites confirmer le matériel et le site déjà connus, et transmettez avec « Relance de la demande n° ' . $o['id'] . '. » au début de resume.'
            . ' S\'il appelle pour l\'annuler (test, problème réglé, plus besoin) : confirmez-lui l\'annulation, ne posez pas d\'autre question,'
            . ' et transmettez avec « Annulation de la demande n° ' . $o['id'] . '. » au début de resume : elle sera close et l\'équipe prévenue.'
            . ' Sinon, c\'est un nouveau sujet : demandez ce dont il a besoin.';
    } elseif ($derniere && $derniere['statut'] === 'traite' && strtotime((string) ($derniere['traite_at'] ?: $derniere['created_at'])) >= time() - (int) (ma_param($db, 'rep_reouverture_jours', '15') ?: 15) * 86400) {
        $o = $out['derniere_demande'];
        $p[] = 'Dernière demande n° ' . $o['id'] . ($o['objet'] ? ' (' . $o['objet'] . ')' : '') . ' : ' . $o['statut'] . '.'
            . ' Si le client revient pour le même problème (il n\'est pas réglé, il revient), dites-lui que vous rouvrez sa demande et transmettez avec'
            . ' « Relance de la demande n° ' . $o['id'] . '. » au début de resume. Sinon, c\'est un nouveau sujet.';
    } elseif ($recente) {
        $o = $out['derniere_demande'];
        $p[] = 'Dernier contact ' . $ilya($derniere['created_at']) . ($o['objet'] ? ' pour : ' . $o['objet'] : '') . ' (' . $o['statut'] . ').'
            . ' Demandez si c\'est au sujet de cette demande. Si oui, faites confirmer le matériel et le site déjà connus ; sinon, demandez ce dont il a besoin.';
    } elseif ($derniere) {
        $p[] = 'Dernier contact ' . $ilya($derniere['created_at']) . ' : c\'est ancien, ne présumez ni du matériel ni du site. Demandez ce qui l\'amène.';
    }
    if ($materiels && !$out['demande_ouverte']) {
        $p[] = 'Machines connues de ce client : ' . implode(' ; ', $materiels) . '. Pour un nouveau sujet, vous pouvez les proposer ("C\'est pour le '
            . explode(' n° ', explode(' (', reset($materiels))[0])[0] . ' ou pour une autre machine ?"), sans jamais supposer laquelle. Une machine non listée est une nouvelle machine : recueillez-la normalement.';
    }
    if ($distributeur) {
        $p[] = 'Un distributeur a plusieurs clients et machines : demandez toujours pour quel matériel et quel site il appelle, sauf s\'il relance une demande en cours.';
    }
    if (trim((string) $out['notes']) !== '') {
        $p[] = 'Note de l\'équipe (ne pas lire au client) : ' . trim((string) $out['notes']);
    }
    $p[] = ma_claire_regles(ma_civilite_de($out['contact'])[0] ?: ($out['civilite'] ?? null));
    $out['contexte'] = implode(' ', $p);
    return $out;
}

// ------------------------------------------------------------------ Relances : le client rappelle pour une demande existante

/** La demande n° $id, si elle appartient bien à ce client (même numéro, même e-mail ou même fiche client). */
function ma_rep_demande_du_client(PDO $db, int $id, array $d): ?array
{
    $st = $db->prepare('SELECT * FROM rep_demandes WHERE id = ?');
    $st->execute([$id]);
    $x = $st->fetch();
    if (!$x) {
        return null;
    }
    $tel = ma_tel_cle($d['tel'] ?? $d['telephone'] ?? null);
    $email = str_contains((string) ($d['email'] ?? ''), '@') ? mb_strtolower(trim((string) $d['email'])) : null;
    if (($tel && $tel === ma_tel_cle($x['tel'])) || ($email && $email === mb_strtolower(trim((string) $x['email'])))) {
        return $x;
    }
    if ($tel && $x['client_id']) {
        $c = $db->prepare('SELECT tel, autres_tels FROM rep_clients WHERE id = ?');
        $c->execute([$x['client_id']]);
        $f = $c->fetch();
        if ($f && ($tel === (string) $f['tel'] || in_array($tel, ma_csv($f['autres_tels'] ?? ''), true))) {
            return $x;
        }
    }
    return null;
}

/**
 * Le client revient sur une demande : si elle est ouverte, on relance l'équipe ; si elle a été fermée
 * récemment, on la rouvre. Pas de doublon : ce que le client a dit s'ajoute à la demande existante.
 * Rend la même forme que ma_rep_creer_demande : le scénario Make envoie l'e-mail et le SMS de relance.
 */
function ma_rep_relancer(PDO $db, array $x, array $d, string $mode): array
{
    $now = ma_now();
    $id = (int) $x['id'];
    $canal = ma_canal($d);
    $dit = trim(preg_replace('/(?:relance|annulation)\s+(?:de\s+)?(?:la\s+)?demande\s+n\W{0,2}\s*\d+\.?/iu', '', (string) ($d['resume'] ?? ($d['type_panne'] ?? ''))));
    $conversation = $mode === 'reponse';
    $annulation = $mode === 'annulation';
    $dejaClose = $x['statut'] === 'traite';
    $maj = $conversation || $annulation ? ['derniere_relance' => $now] : ['nb_relances' => (int) $x['nb_relances'] + 1, 'derniere_relance' => $now];
    if ($annulation && !$dejaClose) {
        $maj += ['statut' => 'traite', 'traite_at' => $now, 'traite_par' => 'Annulée par le client'];
    }
    $urgentMaintenant = !$annulation && $x['service'] === 'SAV' && ma_rep_urgent($d);
    if ($urgentMaintenant && $x['priorite'] !== 'URGENT') {
        $maj['priorite'] = 'URGENT';
        $maj['justification_urgence'] = ma_str($d['justification_urgence'] ?? null) ?? $x['justification_urgence'];
    }
    if ($mode === 'reouverture') {
        $maj['statut'] = 'a_traiter';
    }
    foreach (['email', 'code_postal', 'numero_serie', 'modele'] as $k) {
        if (trim((string) ($x[$k] ?? '')) === '' && trim((string) ($d[$k] ?? '')) !== '' && ($k !== 'email' || str_contains((string) $d[$k], '@'))) {
            $maj[$k] = trim((string) $d[$k]);
        }
    }
    $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($maj)));
    $db->prepare("UPDATE rep_demandes SET $sets WHERE id = ?")->execute([...array_values($maj), $id]);
    if (!empty($d['fiche_id'])) {
        $db->prepare("UPDATE rep_fiches SET transmis_at = COALESCE(transmis_at, ?) WHERE id = ?")->execute([$now, (int) $d['fiche_id']]);
    }
    $st = $db->prepare('SELECT * FROM rep_demandes WHERE id = ?');
    $st->execute([$id]);
    $apres = $st->fetch();

    // Qui relancer : ceux qui ont la demande, et la personne qui l'a prise ou fermée.
    $personnes = [];
    $noms = array_filter(array_unique([$apres['pris_par'], $apres['traite_par']]));
    foreach ($noms as $nom) {
        $q = $db->prepare("SELECT * FROM rep_contacts WHERE actif = 1 AND (lower(nom) = lower(?) OR lower(nom) LIKE lower(?)) ORDER BY length(nom) LIMIT 1");
        $q->execute([$nom, $nom . ' %']);
        if ($p = $q->fetch()) {
            $personnes[$p['id']] = $p;
        }
    }
    $to = ma_liste_emails($apres['dest_to']);
    $sms = [];
    foreach (array_filter(explode(';', (string) $apres['dest_sms'])) as $m) {
        $sms[$m] = $m;
    }
    foreach ($personnes as $p) {
        $to += ma_liste_emails($p['email'] ?? null);
        if ($apres['service'] === 'SAV' && ($m = ma_mobile_sms($p['mobile'] ?? null))) {
            $sms[$m] = $m;
        }
    }
    if ($conversation) {
        $sms = [];
    }
    $nomsListe = implode(', ', array_unique(array_filter(array_merge(array_column($personnes, 'nom'), [$apres['destinataires']]))));
    $quand = ma_date_fr($now);
    if ($conversation) {
        $dit = trim((string) ($d['message_client'] ?? '')) ?: $dit;
    }
    $intro = $annulation
        ? 'Demande ANNULÉE par le client : il a rappelé ' . $quand . ' (' . (MA_CANAUX[$canal][1] ?? '') . ') pour l\'annuler.'
            . ($dejaClose ? ' Elle était déjà marquée traitée.' : ' Elle est close : rien à faire de plus.')
            . ($dit !== '' ? ' Ce qu\'il dit : « ' . $dit . ' »' : '')
        : ($conversation
        ? 'Réponse du client par e-mail ' . $quand . ($apres['pris_par'] ? ' (demande suivie par ' . $apres['pris_par'] . ')' : '') . '.'
            . ($apres['statut'] === 'traite' ? ' La demande est marquée traitée : rouvrez-la si une suite est nécessaire.' : '')
            . ($dit !== '' ? ' Ce qu\'il écrit : « ' . $dit . ' »' : '')
        : ($mode === 'reouverture'
            ? 'Demande rouverte : le client a rappelé ' . $quand . ' (' . (MA_CANAUX[$canal][1] ?? '') . '), le problème n\'est pas réglé.'
            : 'Relance du client : il a rappelé ' . $quand . ' (' . (MA_CANAUX[$canal][1] ?? '') . '), sa demande est toujours ouverte'
                . ($apres['pris_par'] ? ' (prise par ' . $apres['pris_par'] . ')' : ' et personne ne l\'a encore prise') . '.')
        . ($apres['rappel_prevu'] && $mode !== 'reouverture' ? (strtotime((string) $apres['rappel_prevu']) < time()
            ? ' Le rappel prévu ' . ma_date_parlee($apres['rappel_prevu']) . ' n\'a pas eu lieu.' : ' Rappel prévu ' . ma_date_parlee($apres['rappel_prevu']) . '.') : '')
        . ((int) $apres['nb_relances'] > 1 ? ' ' . $apres['nb_relances'] . 'e relance.' : '')
        . ($dit !== '' ? ' Ce qu\'il dit : « ' . $dit . ' »' : ''));
    $contenu = ma_rep_message($apres, [
        'marque_libelle' => $apres['marque'] ?? '', 'nature_libelle' => '', 'service' => ma_rep_service($apres['service']), 'marque' => $apres['marque_norm'] ?? '',
        'type_client' => $apres['type_client'] ?? 'direct', 'urgent' => $apres['priorite'] === 'URGENT' && $apres['service'] === 'SAV',
        'departement' => $apres['departement'], 'personnes' => array_values($personnes) ?: [['nom' => $apres['destinataires'] ?: '']],
        'url' => ma_url_base($db), 'lien_interne' => ma_rep_liens($db, $apres)['interne'], 'transfert' => $intro,
    ]);
    $objet = ($annulation ? 'ANNULÉE PAR LE CLIENT' : ($conversation ? 'RÉPONSE DU CLIENT' : ($mode === 'reouverture' ? 'ROUVERTE' : 'RELANCE CLIENT')))
        . ' — demande n° ' . $id . ' — ' . $contenu['objet'];
    $smsTexte = ($annulation ? 'ANNULEE par le client, rien a faire :' : ($mode === 'reouverture' ? 'Demande ROUVERTE' : 'RELANCE client')) . ' n° ' . $id . ' - ' . $contenu['sms_texte'];
    if (mb_strlen($smsTexte) > 320) {
        $smsTexte = mb_substr($smsTexte, 0, 317) . '...';
    }
    $envois = array_values(array_map(fn($a) => ['canal' => 'E-mail', 'a' => $a], $to));
    foreach ($sms as $m) {
        $envois[] = ['canal' => 'SMS', 'a' => ma_tel_lisible($m)];
    }
    ma_rep_evenement($db, $id, $annulation ? 'annulee' : ($conversation ? 'message_client' : ($mode === 'reouverture' ? 'rouverte' : 'relance')), $d['contact'] ?? 'Client', $canal,
        ($annulation ? 'Annulée par le client' . ($dejaClose ? ' (elle était déjà traitée)' : '') . ' — équipe prévenue'
            : ($conversation ? 'Réponse du client par e-mail' : ($mode === 'reouverture' ? 'Rouverte : le client a rappelé, le problème n\'est pas réglé' : 'Le client a rappelé : relance de l\'équipe')))
        . ($urgentMaintenant && $x['priorite'] !== 'URGENT' ? ' — passée en URGENT' : ''),
        ['texte' => $dit, 'envois' => $envois]);
    $db->prepare('INSERT INTO executions_log(scenario, date, statut, type_evenement, resume) VALUES (?,?,?,?,?)')
        ->execute([$canal === 'chat' ? 'chatbot' : 'repondeur', $now, 'ok', $annulation ? 'demande_annulee' : ($mode === 'reouverture' ? 'demande_rouverte' : 'demande_relancee'),
            'Demande ' . $id . ' ' . ($annulation ? 'annulée' : ($conversation ? ': réponse du client transmise' : ($mode === 'reouverture' ? 'rouverte' : 'relancée'))) . ($conversation ? '' : ' par le client')
                . ' → ' . ($nomsListe ?: implode(', ', $to))]);
    if (!$conversation) {
        ma_rep_notifier_client($db, $apres, $annulation ? 'annulee' : ($mode === 'reouverture' ? 'rouverte' : 'relance_client'));
    }
    $rt = ['to' => implode(';', array_values($to)), 'cc' => '', 'sms' => implode(';', array_values($sms)), 'urgent' => $apres['priorite'] === 'URGENT',
        'regle_libelle' => $annulation ? 'Annulée par le client' : ($conversation ? 'Réponse du client' : ($mode === 'reouverture' ? 'Demande rouverte' : 'Relance du client')), 'notes' => [], 'personnes' => array_values($personnes),
        'objet' => $objet, 'mail_html' => $contenu['mail_html'], 'sms_texte' => $smsTexte, 'marque' => $apres['marque_norm'], 'nature' => $apres['nature'],
        'type_client' => $apres['type_client'], 'type_equipement' => $apres['type_equipement'], 'departement' => $apres['departement'], 'regle_id' => null];
    $st->execute([$id]);
    $apres = $st->fetch();
    return ['id' => $id, 'demande' => $apres, 'rt' => $rt, 'liens' => ma_rep_liens($db, $apres), 'relance' => $mode];
}

/** Date dite à voix haute, par rapport à maintenant : « aujourd'hui à 15h », « demain mercredi 30/09 à 10h », « hier ». */
function ma_date_parlee(?string $dt, bool $jourComplet = false): string
{
    $t = $dt ? strtotime($dt) : false;
    if (!$t) {
        return '';
    }
    $jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    $j = $jours[(int) date('w', $t)] . ' ' . date('d/m', $t);
    $heure = date('H:i', $t) !== '00:00' ? ' à ' . date('G\hi', $t) : '';
    $ecart = (int) round((strtotime(date('Y-m-d', $t)) - strtotime(date('Y-m-d'))) / 86400);
    if ($jourComplet) {
        return $j . $heure;
    }
    return match ($ecart) {
        0 => "aujourd'hui" . $heure,
        1 => 'demain ' . $j . $heure,
        -1 => 'hier ' . $j . $heure,
        default => 'le ' . $j . $heure,
    };
}
