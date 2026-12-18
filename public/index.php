<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Database;

Flight::set('flight.views.path', __DIR__ . '/../views');


// Vérifie qu'une date AAAA-MM-JJ existe vraiment (le 2026-02-30 est refusé)
function dateValide($texte)
{
    $d = DateTime::createFromFormat('!Y-m-d', $texte);
    if ($d === false || $d->format('Y-m-d') !== $texte) {
        return false;
    }
    return true;
}

// Retourne le message du premier refus, ou null si tout est correct.
function controlerReservation($pdo, $client, $menu, $couverts, $dateDebut, $dateFin, $dateJour)
{
    // ---------- R1 : saisies correctes ----------
    if (mb_strlen($client) < 1 || mb_strlen($client) > 40) {
        return "R1 : le nom du client doit avoir de 1 à 40 caractères.";
    }
    if (!preg_match('/^[0-9]{1,3}$/', $couverts) || (int)$couverts < 1 || (int)$couverts > 50) {
        return "R1 : les couverts par jour doivent être un entier de 1 à 50.";
    }
    $couverts = (int)$couverts;

    $req = $pdo->prepare('SELECT prix FROM menus WHERE code = ?');
    $req->execute([$menu]);
    if ($req->fetch() === false) {
        return "R1 : ce menu n'existe pas.";
    }

    if (!dateValide($dateDebut) || !dateValide($dateFin)) {
        return "R2 : les dates doivent être au format AAAA-MM-JJ et exister.";
    }
    if ($dateFin < $dateDebut) {
        return "R2 : la date de fin ne peut pas être avant la date de début.";
    }
    $nbJours = (new DateTime($dateDebut))->diff(new DateTime($dateFin))->days + 1;
    if ($nbJours > 5) {
        return "R2 : la durée est de 5 jours au maximum.";
    }

    if (!dateValide($dateJour)) {
        return "R3 : la date du jour est invalide.";
    }
    $minimum = (new DateTime($dateJour))->modify('+2 days')->format('Y-m-d');
    if ($dateDebut < $minimum) {
        return "R3 : le premier jour doit être au moins 2 jours après la date du jour.";
    }

    $jour = new DateTime($dateDebut);
    for ($i = 0; $i < $nbJours; $i++) {
        $texteJour = $jour->format('Y-m-d');
        $req = $pdo->prepare("SELECT COALESCE(SUM(couverts), 0) FROM reservations
                              WHERE statut = 'confirmee' AND date_debut <= ? AND date_fin >= ?");
        $req->execute([$texteJour, $texteJour]);
        $dejaReserves = (int)$req->fetchColumn();
        if ($dejaReserves + $couverts > 120) {
            return "R4 : plus assez de places le $texteJour (déjà $dejaReserves couverts, maximum 120).";
        }
        $jour->modify('+1 day');
    }

    return null; // tout est correct
}



// Page d'accueil : formulaire de réservation et liste des réservations.
Flight::route('GET /', function () {
    $pdo = Database::connexion();

    Flight::render('accueil', [
        'reservations' => $pdo->query('SELECT * FROM reservations ORDER BY date_debut, id')->fetchAll(),
        'menus' => $pdo->query('SELECT code, libelle, prix FROM menus ORDER BY prix')->fetchAll(),
        'message' => null,        // texte affiché en haut de page
        'type' => 'succes',       // 'succes' ou 'erreur'
        'saisie' => [],           // valeurs à remettre dans le formulaire
        'dateJour' => '2026-03-02',
    ]);
});

function afficherAccueil(string $message, string $type, array $saisie, string $dateJour): void
{
    $pdo = Database::connexion();

    Flight::render('accueil', [
        'reservations' => $pdo->query('SELECT * FROM reservations ORDER BY date_debut, id')->fetchAll(),
        'menus' => $pdo->query('SELECT code, libelle, prix FROM menus ORDER BY prix')->fetchAll(),
        'message' => $message,
        'type' => $type,
        'saisie' => $saisie,
        'dateJour' => $dateJour,
    ]);
}

Flight::route('POST /reserver', function () {
    $donnees = Flight::request()->data->getData();

    $client    = trim($donnees['client'] ?? '');
    $menu      = trim($donnees['menu'] ?? '');
    $couverts  = trim($donnees['couverts'] ?? '');
    $dateDebut = trim($donnees['date_debut'] ?? '');
    $dateFin   = trim($donnees['date_fin'] ?? '');
    $dateJour  = trim($donnees['date_jour'] ?? '');

    $pdo = Database::connexion();

    // Valeurs à remettre dans le formulaire en cas de refus
    $saisie = [
        'client' => $client,
        'menu' => $menu,
        'couverts' => $couverts,
        'date_debut' => $dateDebut,
        'date_fin' => $dateFin,
    ];

    $erreur = controlerReservation($pdo, $client, $menu, $couverts, $dateDebut, $dateFin, $dateJour);
    if ($erreur !== null) {
        afficherAccueil($erreur, 'erreur', $saisie, $dateJour);
        return;
    }

    $stmt = $pdo->prepare(
        'INSERT INTO reservations
            (client, menu, couverts, date_debut, date_fin, montant, statut, date_reservation)
         VALUES
            (:client, :menu, :couverts, :date_debut, :date_fin, 0, :statut, :date_reservation)'
    );
    $stmt->execute([
        ':client' => $client,
        ':menu' => $menu,
        ':couverts' => (int) $couverts,
        ':date_debut' => $dateDebut,
        ':date_fin' => $dateFin,
        ':statut' => 'confirmee',
        ':date_reservation' => $dateJour,
    ]);

    $id = $pdo->lastInsertId();

    afficherAccueil("Réservation n° $id enregistrée pour $client.", 'succes', [], $dateJour);
});

Flight::start();