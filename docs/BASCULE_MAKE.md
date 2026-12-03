# Bascule des scénarios Make vers l'API MULTIAIR

État au 30/09/2026. Base API : `https://multiairfrance.store/calculateurs/interne/MULTIAIR/api.php?r=…`
(header `X-Api-Key`). Chaque blueprint d'origine a été sauvegardé avant modification.

## Modes de bascule

- **Double écriture** : les modules Google Sheets restent en place, les appels API sont ajoutés
  à côté. Aucun risque de perte : on compare les deux pendant la période de contrôle.
- **Bascule directe** : les modules Google Sheets sont remplacés par des appels API. Retenu quand
  le scénario lit ses propres données (le Sheet devient inutilisable en parallèle).

## Scénarios

| Scénario | ID | Mode | Ce qui change |
|---|---|---|---|
| Chatbot Claire v11 | 9295374 | double écriture | log conversation et lead envoyés aussi à l'API ; mail interne, accusé de réception et SMS conditionnés à `nouveau = true` (fin des envois en double) ; lien du mail interne vers MULTIAIR |
| CSO analyse des devis | 9775498 | double écriture | lignes converties en JSON puis 1 appel `cso/devis` remplaçant à terme 7 modules Sheets |
| CSO relances | 9776471 | directe | source = `cso/devis/relances_dues` ; chaque envoi trace `cso/relances` |
| Claire ADV | 9209946 | ajout | journalisation `adv/demandes` ; router AUTO (client) / ESCALADE (validation humaine) ; échec agent tracé en ERREUR |
| Répondeur IA V2 | 9582857 | directe | fiches et demandes via API ; lookup distributeur via API ; **attente 10 min supprimée** (assurée par le scénario de relance) |
| Répondeur IA V3 | 9583172 | directe | recherche de fiche, mises à jour et demandes via API ; 6 `updateCell` remplacés par 1 appel |
| Aiguilleur WhatsApp | 9583010 | partielle | fiche VAPI via API ; `Leads WCF` reste sur Sheets tant que ce Sheet n'est pas partagé |
| Relance 10 min | 9791097 | directe | source = `rep/fiches/find?older_than_min=10` |
| Prime CEE — WCF A | 9324836 | double écriture | lead envoyé aussi à `cee/leads` |
| Prime CEE — WCF B | 9339470 | double écriture | conversation et actions envoyées aussi à `cee/conversations` et `cee/actions` |

## Destinataires des mails

Tous les mails de transmission lisent désormais la table de routage de la page MULTIAIR
(onglets Répondeur IA, Chatbot Claire, Claire ADV). Repli automatique sur
cyril.mortier@airwco.com si la clé est inconnue. Plus aucune adresse en dur à modifier dans Make.

## Point de vigilance immédiat — relances CSO

Les 18 devis importés du Google Sheet sont tous au statut « En attente » avec une date de
relance 1 déjà dépassée (12/09 ou 14/09). Au prochain passage du scénario de relances
(mardi 15/09 à 08:00), **18 mails de relance partiront aux clients réels**, en copie de leur
commercial. Ce comportement existait déjà avant la bascule : l'ancien scénario lisait les mêmes
dates dans le Sheet et aurait envoyé les mêmes mails. Trois options avant demain matin :

1. Laisser partir, si ces relances sont effectivement dues.
2. Repousser les dates ou passer certains devis en « Gagne » / « Perdu » / « Sans suite »
   directement dans l'onglet CSO de la page (le scénario ignore ces trois statuts).
3. Mettre le scénario 9776471 en pause dans Make le temps de trier.

## Incidents du 14/09 et corrections

**Table `routage` absente en production.** La page affichait « no such table: routage » et l'API
répondait en erreur sur les leads du chatbot. La base déposée était restée dans sa version
initiale : la mise à niveau se déclenchait sur la date du fichier `schema.sql`, qui change selon
le mode de transfert FTP. `ma_migrate()` vérifie désormais réellement les tables et colonnes
présentes, crée ce qui manque et reprend l'ancienne table `chat_routage`. Les contrôles
correspondants ont été ajoutés à `check.php`.

**Adresses de routage invalides dans le chatbot.** Les deux premiers leads du 14/09 ont écrit
la valeur `14` dans les colonnes « Service destinataire » et « Envoyé à » du Sheet, et les mails
internes ont échoué (« Invalid email address in parameter to / cc »). En cause, l'expression
`get(14; "1")` des modules 14 et 16 qui renvoyait le nombre 14 au lieu du contenu de la ligne
de routage. Ce défaut datait des modifications du 10/09 et n'avait jamais été déclenché faute
de lead depuis. Correction : les modules 14 et 16 sont supprimés, le routage vient maintenant
de la réponse de `chat/leads`, avec repli sur cyril.mortier@airwco.com si l'API ne répond pas.
Le filtre « Lead exploitable » a été déplacé sur l'appel API.

## Comportement en cas de panne de l'API

Les modules HTTP sont réglés sur « ne pas traiter les codes d'erreur comme des erreurs ».
Conséquence : si l'API répond 404, 401 ou 500 (mauvaise URL, mauvaise clé, bug), le scénario
continue normalement — les Google Sheets sont écrits et les mails partent comme avant, seule
la remontée vers MULTIAIR est perdue. C'est le mode de défaillance le plus probable et il est
sans danger. En revanche, si le serveur est totalement injoignable (panne d'hébergement,
délai de 40 s dépassé), le gestionnaire « Ignore » arrête le traitement de ce message : la
ligne concernée ne sera écrite ni dans MULTIAIR ni dans le Sheet. Risque faible, à surveiller
pendant la période de double écriture en comparant les deux sources.

## Retrait des Google Sheets (30/09/2026)

Plus aucun scénario actif n'écrit ni ne lit de Google Sheet, à une exception près (voir plus bas).
La plateforme MULTIAIR est désormais la seule source.

| Scénario | ID | Modules retirés | Remplacement |
|---|---|---|---|
| Chatbot Claire v12 | 9295374 | 7 (journal des leads), 12 (journal des conversations) | `chat/leads`, `chat/messages` (déjà en place) |
| CSO analyse des devis | 9775498 | 4 (lecture colonne B) et toute la branche Sheets (router 6 : ajout, mise à jour, lignes, suppression des anciennes lignes) | `cso/devis`, qui gère déjà nouveau devis et révision |
| Prime CEE — WCF A | 9324836 | 4 et 6 (ajout `Leads WCF`) | `cee/leads` ; les filtres « Téléphone fourni » / « Pas de téléphone » passent sur les modules 20 et 21 |
| Prime CEE — WCF B | 9339470 | 7 et 15 (lecture `Leads WCF`), 16 (comptage), 10, 12, 13, 14 (ajouts Conversations/Actions WCF) | 1 appel `cee/leads/find` (module 7) ; filtre « Lead connu sur la plateforme » sur l'agent ; nombre de simulations = `nb_simulations` ; filtres de profil déplacés sur 23, 24, 25 |
| Aiguilleur WhatsApp | 9583010 | 50 (lecture `Leads WCF`), 51 (agrégateur) | 1 appel `cee/leads/find` (module 50) ; mêmes règles de tri (fiche VAPI la plus récente contre lead CEE le plus récent) |

Reprise de l'historique `Leads WCF` : le Sheet ne contenait que 2 lignes (tests du 28/07 et du
02/09). Elles ont été reprises sur la plateforme par un scénario ponctuel, supprimé ensuite.
Aucun formulaire CEE n'avait été reçu depuis l'ajout de l'appel `cee/leads` (14/09), d'où la table
vide avant la reprise.

**Exception conservée : Jeu Mauguière (9356263).** Ce scénario n'a pas d'équivalent sur la
plateforme : son Sheet est son unique stockage, ce n'est pas un doublon. Il reste tel quel.

Les Sheets peuvent être archivés (ne pas les supprimer tout de suite : ils gardent l'historique
d'avant la bascule).

## Relances CSO : envoi par petits lots (05/10/2026, correctif 34)

one.com bloque les envois en rafale : le lundi 28/09 et le lundi 05/10, le scénario 9776471 s'est
arrêté en erreur après 60 mails envoyés en moins d'une minute, et les relances suivantes sont
restées en attente jusqu'au lendemain.

- `cso/devis/relances_dues` ne renvoie plus qu'un lot (les plus anciennes d'abord). Taille du lot :
  paramètre `cso_relances_par_passage` (15 par défaut), ou `&limit=…` dans l'URL (0 = sans limite).
  La réponse indique `nb` (lot envoyé) et `total` (toutes les relances dues).
- Dans Make, le scénario passe toutes les 30 minutes de 8 h à 11 h, du lundi au vendredi
  (7 passages, soit jusqu'à 105 relances par jour). Un passage sans relance due coûte 1 crédit.

## Boîte service clients : chaque e-mail devient une demande (05/10/2026, correctifs 36 et 37)

Avant : le scénario Claire ADV (9209946) ne savait traiter que les demandes de prix d'équipements et
de maintenance. Un e-mail SAV (ex. « Demande de dépannage urgente » de Veolia, 05/10) partait en
ESCALADE à l'adresse de validation ADV, hors du circuit des demandes : le SAV (Julien Jardin) n'était
pas prévenu.

Maintenant, côté plateforme (`adv/demandes` POST, `ma_email_demande`) :
- l'e-mail reste journalisé comme avant (onglet « Boîte service clients »), Claire ADV continue de
  répondre aux demandes de prix ;
- il devient aussi une demande numérotée, canal « e-mail » : service deviné (panne → SAV, facture → compta,
  candidature → RH, prix/matériel → commerce), téléphone, code postal du site, marque, urgence et société
  lus dans l'e-mail, puis routage par les règles habituelles ;
- l'équipe concernée est prévenue (e-mail par le scénario « Suivi client », SMS pour le SAV), le client
  reçoit son n° et son lien de suivi ;
- une réponse à un de nos e-mails de suivi (« demande n° 63 ») relance la demande existante au lieu d'en créer une ;
- e-mails internes et e-mails écartés par les filtres (RECU) : pas de demande ;
- dans le détail d'un e-mail reçu avant le correctif : aperçu du routage (service, destinataires, règle) et
  deux boutons « Créer et prévenir l'équipe et le client » / « … l'équipe seulement » (correctif 37) ;
- les demandes de pièces (filtres, kits, clapets, entretien…) partent en « devis pièces » et non « devis équipement ».
- interrupteur : paramètre `adv_demandes_auto` (1 par défaut, 0 pour couper).

Scénario Make 9209946 mis à jour le 05/10 (prompt de Claire ADV inchangé, vérifié) :
1. Module 20 `adv/demandes` : `pieces_jointes`, `equipe_par_make` = 1, `ticket_dans_reponse` = 1.
2. Module 30 : e-mail à l'équipe de la demande (`equipe_to`, `equipe_cc`, `equipe_objet`, `equipe_html`), répondre à
   l'expéditeur, **pièces jointes de l'e-mail d'origine**. En cas d'erreur (pièces trop lourdes), module 31 : même
   e-mail sans pièces jointes avec un avertissement.
3. Modules 33-34 : SMS SAV par Brevo (`equipe_sms`, `equipe_sms_texte`).
4. Module 5 (réponse automatique de Claire) : corps = `20.data.mail`, qui se termine par le n° de demande et le lien de suivi.
5. Module 21 (escalade ADV) : seulement si la demande est commerciale (validation d'une proposition de prix).

Pièces jointes gardées sur la plateforme (correctif 38, scénario 9209946 du 05/10) :
- table `rep_pieces`, fichiers dans `data/pieces/` (dossier fermé au web), servis par `api.php?r=rep/demandes/{id}/pieces/{pid}`
  (connexion) ou `demande.php?t=…&piece={pid}` (lien de l'équipe) ; lecture partielle gérée (vidéos sur iPhone) ;
- Make (modules 36-37) envoie chaque pièce jointe de l'e-mail à `rep/demandes/{id}/pieces` (multipart, champ `fichier`),
  sauf les petites images de signature ; l'e-mail à l'équipe garde aussi les pièces jointes ;
- l'équipe peut ajouter photos, vidéos ou documents depuis la plateforme et depuis le lien reçu par e-mail / SMS ;
- limite : paramètre `pieces_max_mo` (250 Mo) et limites PHP du serveur (`upload_max_filesize`, `post_max_size`) ;
  un fichier refusé reste listé avec la raison, pour aller le chercher dans l'e-mail d'origine.
- Vérifié le 05/10 : l'exécution Veolia (demande n° 86) relancée avec le nouveau scénario a rangé la vidéo de 18 Mo
  dans la demande ; lecture partielle OK en ligne.
- Module 5 (réponse automatique de Claire) : seulement si l'e-mail est nouveau (`20.data.action` ≠ updated),
  pour ne jamais répondre deux fois au même e-mail (rejeu Make, relance d'exécution).
- Service « RH » ajouté dans la fiche d'une personne (Équipe et accès).
- Correctif 39 : « RH » devient un service de demande à part entière (candidatures, recrutement : chat, e-mail,
  téléphone), avec l'accès « Service RH » (ne voit que les demandes RH) et le filtre RH dans les listes.
  Les demandes de recrutement déjà classées « à orienter » passent en RH au premier chargement.

Reclassement des e-mails déjà reçus (05/10) :
- demandes créées : Veolia n° 86 (SAV urgent, Julien Jardin, client prévenu), ETE FLOEX n° 87, Richardson n° 88,
  Vasconcelos n° 89, TEC-ASI n° 90, Valorys n° 91 (équipe prévenue, client non prévenu) ;
- rattachés à la demande déjà ouverte par le chatbot : candidature → n° 85, Rubix → n° 80, Quickparts → n° 78 ;
- laissés tels quels : e-mails internes (tests, réaction Teams), Joozeo et TG Filter (fournisseurs).

Pièces jointes des anciens e-mails récupérées (05/10, relance des exécutions Make) :
- module 21 (escalade ADV) : lui aussi seulement si l'e-mail est nouveau (`20.data.action` ≠ updated) ;
- module 37 : filtre « hors logos » corrigé — Make nomme les champs `contentId` et `fileSize` (pas `cid` / `size`) ;
  une image intégrée à la signature de moins de 30 Ko n'est plus rangée ;
- rangées : candidature n° 85 (CV + lettre de motivation), Richardson n° 88 (facture PDF + image), GIMAEX n° 89
  (2 PDF, 1,6 et 8,4 Mo), Quickparts n° 78 (photo), TEC-ASI n° 90 (image), Rubix n° 80 (3 PDF), Valorys n° 91 (image),
  ETE FLOEX n° 87 (2 photos WhatsApp) ; aucun e-mail ni SMS reparti (vérifié au nombre d'opérations) ;
- correctif 40 : relancer un e-mail déjà « traité » ou « validé » ne le remet plus « à valider »
  (statut, texte envoyé et date d'envoi conservés).

Prix des équipements tirés du tarif Multiair en vigueur (05/10) :
- base Supabase du tarif (projet `tarif_wcf`) : fonction publique `prix_tarif_claire_brut(text)` appelée en POST text/plain
  (corps = références séparées par « ; »), clé dans l'en-tête `x-cle-claire` (empreinte SHA-256 dans la table
  `cles_outils`, sans accès public) ; `prix_tarif_claire` / `prix_tarif_claire_txt` restent internes (pas d'accès anon) ;
  lecture seule ;
  renvoie pour chaque référence ou nom de modèle : statut (actif / obsolete / introuvable), désignation, prix tarif HT,
  puissance, débit, pression — jamais de remise ni de prix distributeur ;
- Claire ADV (9209946) : 3e outil « Prix tarif en vigueur » (appel GET de la fonction) ; consignes : les références se
  choisissent avec le catalogue, le prix vient uniquement du tarif ; référence obsolète ou introuvable → remplacée ou
  escalade ; tarif injoignable → escalade ;
- constaté au test : le catalogue de Claire avait des prix périmés (RLR15 XV PM 10 : 10 121 € au lieu de 10 323 € ;
  RLR15 V PM : 13 809 € au lieu de 14 085 €).
- Outil d'agent Make : un champ rempli par l'IA vaut exactement `{{1.<nom du champ>}}` (ici `data` = `{{1.data}}`),
  déclaré dans `metadata.expect` (type text) avec une aide `metadata.restore.expect.<champ>.extra.aiHelp` ;
  une valeur glissée dans l'URL ou dans `qs` part vide.

Mauguière et Pneumatech chiffrés comme Worthington (05/10) :
- fonction `tarif_claire_recherche(text)` (POST text/plain, même clé en en-tête) : recherche par critères
  « marque=mauguiere; puissance_ch=15; pression=10; debit_min=80; mots=vsd chassis seul » ; renvoie jusqu'à 40 produits
  avec technologie et configuration déduites (Mauguière : MAVP V = niveau 3 / V PM, MAVX V = niveaux 1-2 / XV PM,
  MAVD V = niveau 0 / V classique ; lettres R = réservoir, S = sécheur, F = filtres) ;
- prix nul dans le tarif = statut « sur_devis » (jamais chiffré : traité comme un cas LEAD) — aussi dans `prix_tarif_claire` ;
- Claire ADV : 4e outil « Recherche tarif par critères » ; Mauguière et Pneumatech suivent les mêmes règles et modèles de
  réponse que Worthington (une seule marque par proposition) ; Abac reste transmis au contact interne ;
- l'ancienne `recherche_tarif_claire_brut` (première version) n'est plus utilisée et n'est plus accessible au public ;
  sa suppression reste bloquée côté Supabase (le `drop` n'aboutit pas) — à refaire depuis l'éditeur SQL :
  `drop function public.recherche_tarif_claire_brut(text);`
- testé le 05/10 : « Mauguière vitesse variable 15 ch 10 bar châssis » → MAVX V 141 10 (9 807 €) et MAVP V 141 13
  (14 085 €), le MAVD V 151 « sur devis » écarté.

Incident du 28/10 — base SQLite abîmée (« database disk image is malformed ») :
- constat : à 8 h 00 min 50 s, pendant la salve de relances CSO (deux appels Make dans la même seconde), la base
  s'est abîmée ; ensuite toute écriture dans `executions_log` échoue, et chaque route qui journalise répond 500
  alors que son travail est fait (ex. transfert de la demande 103 : fait deux fois, erreur affichée) ; les relances
  CSO sont reparties à chaque passage de 8 h à 10 h 30 (voir plus bas) ;
- toutes les tables restaient lisibles : export CSV complet fait le 28/10 avant toute intervention ;
- correctif 41 (lib.php, api.php) :
  - `logEvent` ne fait plus jamais échouer l'opération (erreur seulement dans le journal PHP) ;
  - `GET api.php?r=base` : état (version SQLite, taille, contrôle rapide, `?complet=1` pour integrity_check,
    lignes par table, sauvegardes) ; `POST base/sauvegarder` ; `POST base/reparer` : reconstruction dans un fichier
    neuf (tables recopiées sans passer par les index, compteurs AUTOINCREMENT repris, index recréés),
    integrity_check, puis bascule ; pendant la réparation les autres requêtes attendent (verrou
    `data/maintenance.lock`, 20 s au plus) ; l'ancien fichier est gardé dans `data/sauvegardes/…_corrompue.sqlite` ;
    s'il manque des lignes, rien n'est basculé (sauf `{"forcer":1}`) ; clé API ou compte administrateur ;
  - sauvegarde quotidienne automatique (`VACUUM INTO`, 7 gardées, `data/sauvegardes`, fermé au web) avec
    contrôle rapide ; en cas d'anomalie, e-mail à `recovery_email` ;
  - export CSV des tables sans colonne `id` (parametres, routage) réparé ;
  - transfert : si la demande est déjà chez la personne choisie, rien n'est renvoyé — message « Déjà transférée à …
    le … » et choix « Lui renvoyer quand même ? » (champ `confirmer` côté API) ; évite les e-mails en double
    (la demande 103 était partie 4 fois chez Eric Rouhier) ;
  - droits relus à chaque page (`ma_user_actualiser`) : un passage administrateur ou un changement de service
    s'applique sans se reconnecter, une personne désactivée est déconnectée (avant : droits figés dans la session
    jusqu'à 30 jours) ;
  - l'accès « Service RH » peut se connecter (il manquait dans la vérification du mot de passe).
- conséquence côté Make : « CSO — Relances devis » (9776471) envoie l'e-mail PUIS enregistre la relance ; l'enregistrement
  (annulé à cause du journal) répondait 500 sans que Make le traite comme une erreur (handleErrors désactivé) ;
  les 15 devis « dus » ont donc reçu la même relance à chaque passage (8 h 30 → 10 h 30, 5 à 6 fois) ;
  scénario désactivé le 28/10 vers 10 h 45, à réactiver après réparation de la base ;
- testé sur une copie abîmée au même endroit (index du journal) : écriture concurrente mise en attente puis
  écrite dans la base neuve, aucune ligne perdue, integrity_check ok.

Réparation du 29/10 et rattrapage :
- base reconstruite le 29/10 à 14 h 12 (`POST base/reparer`) : integrity_check ok, 23 tables, 8 434 lignes, aucune
  perte ; ancien fichier gardé (`data/sauvegardes/multiair_2026-10-29_141223_corrompue.sqlite`) ; le journal
  s'écrit de nouveau ;
- pendant la panne (28/10 8 h 00 → 29/10 14 h 12), Make a tourné normalement mais rien n'a été enregistré :
  - Claire ADV : 3 e-mails du 29/10 (10 h 13, 13 h 41, 14 h 01) ; la réponse de Claire est quand même partie au client
    (l'ancien filtre du module 5 laissait passer quand la plateforme ne répondait pas) ; l'e-mail de 10 h 13 (Rubix,
    relance OUTILACIER) a été rejoué → demande 106 ; les deux autres sont rejoués après 16 h, une fois passées les
    2 heures de garde (voir Claire v9) ;
  - CSO analyse des devis (9775498) : 50 exécutions à rejouer (devis PDF et réponses de clients, celles à 4 opérations
    et plus ; celles à 2 opérations sont les copies des relances, sans rien à enregistrer). À rejouer une par une,
    dans l'ordre chronologique (pas d'unicité sur `n_offre` : deux rejeux simultanés du même devis créeraient un
    doublon ou inverseraient les versions). Ne pas rejouer une exécution déjà enregistrée : si l'IA relit le PDF un
    peu différemment, l'empreinte change et la plateforme crée une fausse révision (statut et relances remis à zéro).
    Aucun événement CSO n'est au journal entre le 28/10 8 h 00 min 50 s et la réparation : aucune des 50 n'est passée ;
  - relances CSO : les 15 devis relancés en double le 28/10 (ids 373, 375, 377, 378, 380, 381, 389, 391, 392, 517,
    518, 519, 520, 522, 524) figurent toujours dans `relances_dues` ; enregistrer leur relance (`POST cso/relances`,
    `numero` = `relance_due`) AVANT de réactiver 9776471, sinon ils la reçoivent une septième fois.
- relances CSO, nouvelle version prête (non publiée) : chaque route enregistre d'abord la relance (`cso/relances`),
  puis n'envoie l'e-mail que si la plateforme a répondu `ok` ; si l'e-mail échoue, alerte à Cyril (« relance enregistrée
  mais e-mail non parti ») et on passe au devis suivant. Une panne de la plateforme ne peut plus produire de doublons.

Claire ADV v9 (29/10, scénario 9209946) :
- prompt : Claire ne demande plus au client de compléter sa demande (heures, date de mise en service, numéro de série,
  téléphone, photos) ; sans palier d'heures, panne ou intervention → [ESCALADE] immédiate avec un mail sans question
  qui reprend marque, modèle et numéro de série (« transmise dès maintenant à notre service après-vente ») ;
- module 5 (réponse au client) : seulement si la plateforme a enregistré la demande (`envoyer_au_client` = true),
  si c'est une création (pas `updated`) et si l'e-mail date de moins de 2 heures — un rejeu ne renvoie pas de
  seconde réponse ;
- route 41 : si la plateforme répond sans `ok` (500, 503…), alerte à Cyril « E-mail non enregistré sur la plateforme »
  au lieu d'une réponse au client ; module 20 : en cas d'erreur réseau, même alerte (« Plateforme injoignable »).

Claire ADV v10 (29/10, demande de Cyril : « il faut le numéro de série et le nom de la machine, mais pas les heures ») :
- toute demande sur une machine que le client possède déjà (entretien, pièces, panne, réparation, intervention) passe
  par la partie maintenance (sauf marque concurrente, toujours REGLE ABSOLUE 0) ;
- panne, intervention, palier d'heures absent, modèle introuvable : modèle TRANSMISSION, envoyé au client en [AUTO]
  (une escalade n'est jamais envoyée au client : seul l'accusé de réception de la plateforme partait) — « transmise dès
  maintenant à notre service après-vente », avec marque, modèle et numéro de série repris ;
- seules questions permises : le modèle et le numéro de série, s'ils manquent ET si aucune pièce jointe n'accompagne
  l'e-mail (une photo de la plaque signalétique suffit) ; jamais les heures, la date de mise en service, le téléphone ;
- Claire reçoit la liste des pièces jointes (noms et tailles) ; elle ne lit pas leur contenu, mais elles sont
  enregistrées sur la demande (`rep_pieces`, hors logos de signature < 30 Ko) et jointes à l'e-mail envoyé à l'équipe ;
- suffixe T non précisé : plan commun + mention que les lignes sécheur ne concernent que la version T (plus de question).
- v11 (même jour) : une image citée dans le corps en `[cid:…]` (logo de signature, image collée) ne compte pas comme
  pièce jointe — sinon presque tous les e-mails « avaient une pièce jointe » et Claire ne demandait jamais le numéro de série.
- rejeu des e-mails de 13 h 41 et 14 h 01 (Se2M Industrie, Mauguière MAVR 91 270, n° ITJ481545) → demandes 107 et 108 ;
  réponse v10 conforme (modèle et numéro de série repris, aucune question), pas de seconde réponse au client (garde 2 h).
  La 108 (réponse du client : « nous ne connaissons pas […] le nombre d'heures ni l'échéance ») est partie à la compta :
  le mot « échéance » comptait comme mot de facturation. Correctif 42 (lib.php, `ma_email_service`) : « échéance » ne
  compte plus que dans « échéance de paiement / règlement / facture » ou « échéancier ». La 108 est à rattacher à la 107
  (même machine, même client) ; la compta peut l'ignorer.

## Rattrapage approuvé le 29/10 (« ok pour les 3 »)

- 15 relances CSO du 28/10 enregistrées (`POST cso/relances`, numéro = `relance_due`) : 9 devis en « Relance 3 »
  (373, 375, 377, 378, 380, 381, 389, 391, 392), 6 en « Relance 2 » (517, 518, 519, 520, 522, 524) ; date d'envoi
  inscrite : le 29/10 (l'API date la relance du jour) ;
- « CSO — Relances devis » (9776471) : nouvelle version publiée (enregistrer la relance d'abord, n'envoyer l'e-mail que
  si la plateforme répond `ok`, alerte si l'envoi échoue) et réactivée le 29/10 à 17 h 28 ; premier passage le 30/10 à
  8 h ; 81 relances encore dues à ce moment-là (stock accumulé pendant l'arrêt), envoyées par lots de 15 toutes les
  30 min (`cso_relances_par_passage`) ;
- rejeu des 50 analyses CSO manquées, une par une dans l'ordre chronologique (29/10, 17 h 30 → 17 h 45) : 50 SUCCESS,
  aucune erreur au journal ; 37 devis nouveaux, 1 révision (PROFIX MARTINIQUE 987397788 v2, dans le bon ordre),
  5 commandes reçues (OUTILS SERVICES 987391877 → Gagné, BIHR, BOURGES MACHINES A BOIS, AUTODISTRIBUTION 987393048,
  CETIB DEXIS), 4 réponses de clients, 4 « reçu à nouveau sans changement » (déjà enregistrés : aucune fausse
  révision), 2 réponses non rattachées (ANA INDUSTRIE, commande PO-YFF26-0786, sans n° d'offre — probablement le devis
  987397965 ; BAP France « RE: DEVIS + DISPO »).

## Relances internes des demandes : 24 h / 48 h / alerte 72 h (correctif 43)

Demande de Cyril : « des relances au bout de 24/48 h si personne n'a pris ou pas géré ; si au bout de 72 h toujours
rien, un e-mail pour me prévenir afin que je puisse agir ».

- `ma_rep_relances_equipe()` (lib.php), route `rep/relances_equipe` (clé API ou administrateur) : GET = aperçu (rien
  n'est écrit ni envoyé), POST = passe réelle ;
- scénario Make 10068036 « MULTIAIR — Relances internes des demandes » : POST toutes les heures, du lundi au vendredi,
  de 8 h à 18 h — activé le 03/11 à 15 h 37 après dépôt du correctif 44 ; premier passage : 3 alertes 72 h
  (demandes 106, 107, 108) en un seul e-mail, aucun rappel d'équipe ; passage suivant : rien en double ;
- demandes concernées : « à traiter » ou « en cours », arrivées depuis `rep_relances_equipe_depuis` (fixé au premier
  passage à 7 jours avant, pour ne pas envoyer d'un coup l'ancien stock : 58 demandes ouvertes de plus de 7 jours le 29/10) ;
- compteur : heures depuis la dernière action de l'équipe, samedis et dimanches non comptés. Remettent à zéro :
  l'arrivée, une prise en charge, une réouverture, et tout événement fait par une personne depuis la plateforme ou le
  lien interne (note, rappel prévu, transfert, modification, pièce ajoutée…). Ne remettent PAS à zéro : un appel ou une
  relance du client, les étapes automatiques (Claire, Make, la plateforme). Un rappel client prévu plus tard suspend
  les relances ; une fois passé, il compte comme dernière action ;
- 24 h : rappel à la personne qui a pris la demande (son adresse dans l'équipe), sinon à ses destinataires
  (`dest_to` + `dest_cc`), sinon à `rep_repli_email` ; 48 h : second rappel ; 72 h : un seul e-mail récapitulatif à
  `rep_relances_alerte_email` (par défaut `rep_repli_email`, soit Cyril) avec le lien de chaque demande. Une demande
  déjà à 48 h ou 72 h au premier passage ne reçoit que le palier atteint (pas trois e-mails d'un coup) ;
- chaque relance est inscrite dans l'historique de la demande (« Relance interne », avec les destinataires) AVANT
  l'envoi : un passage rejoué ou simultané ne renvoie rien (verrou `data/relances_equipe.lock` en plus) ; résumé de
  chaque passage dans le journal (`relances_equipe`) ;
- réglages (table `parametres`) : `rep_relances_equipe_actif` (0 = arrêt), `rep_relances_equipe_heures` (24 par défaut :
  paliers 24/48/72), `rep_relances_alerte_email`, `rep_relances_equipe_depuis` ;
- envoi par le webhook « Répondeur IA — Suivi client » (9885724), un appel par adresse (événements `rappel_equipe`,
  `alerte_72h`) ;
- testé sur une base de test : 25 h → rappel 24 h aux deux destinataires ; 50 h → rappel 48 h seul ; 80 h → alerte ;
  prise en charge il y a 30 h → rappel à la personne ; note il y a 10 h → rien ; rappel prévu demain → rien ;
  relance du client il y a 5 h → alerte quand même ; modification par Claire → rappel quand même ; second passage →
  rien ; heures ouvrées vendredi 17 h → lundi 17 h = 24 h.

## Lignes des devis CSO invisibles dans le panneau (correctif 44, 02/11)

- constat de Cyril : « dans la partie CSO, je ne vois plus les produits du devis » ; les données sont intactes
  (709 devis, tous avec leurs lignes : 2 117 lignes, versions concordantes) ;
- cause : depuis le nouveau design du 29/09 (dca4515), le corps du panneau latéral est une colonne flex ; dès que le
  panneau dépasse la hauteur de l'écran (toujours le cas pour un devis), les blocs qui défilent eux-mêmes
  (`.tbl-wrap` du tableau des lignes, `pre.raw` des réponses du client) étaient écrasés à 2 px ;
- correctif : `.drawer .db > * { flex-shrink: 0; }` (style.css) — le panneau défile en entier, chaque bloc garde sa
  hauteur ; vérifié sur une copie locale avec les vraies données (tableau de 4 lignes de nouveau visible) ;
- le correctif 44 reprend aussi le 43 (relances internes) : lib.php, api.php, assets/app.js, assets/style.css.
- au passage : relances CSO depuis la réactivation (30/10) : 105 par jour ouvré (7 passages × 15), aucune en double.

## Incident one.com du 03/11 (vérification anti-robot)

- du 02/11 après 17 h 47 au 03/11 vers 13 h, one.com a renvoyé à tout appel automatique vers multiairfrance.store une
  page « Please wait while we verify your request » (proof of work, HTTP 503, serveur Varnish) au lieu de la réponse
  de la plateforme ; un navigateur la passe seul, Make non. Bug côté one.com, levé par leur support ;
- effets : Claire ADV a reçu la page HTML comme réponse de `adv/demandes` ; Make l'a découpée sur les « ; » pour
  l'e-mail à l'équipe (module 30, puis 31) → avertissement « Validation failed for 332 parameter(s). Invalid email
  address in parameter 'to' », aucun e-mail parti ; l'alerte « E-mail non enregistré » (route 41) est bien partie ;
  relances CSO : `relances_dues` illisible → aucun envoi ce matin-là (reprise le lendemain, sans doublon) ;
- rattrapage le 03/11 à 15 h 35 : e-mail ADV de 11 h 47 (candidature spontanée, alternance BTS NDRC) → demande 109,
  service RH, CV et lettre joints (pas de réponse automatique au candidat : garde des 2 h) ; 7 analyses CSO rejouées
  dans l'ordre : 2 devis nouveaux (CAT OI, COFAQ), 3 réponses de clients (ACARA 63, RUBIX, RATP), 1 déjà enregistré
  (DENEUX), 1 réponse non rattachée (Prolians Angers, demande de garantie SG Y 74 90373) ;
- aucun autre scénario n'a appelé la plateforme pendant la coupure (répondeur, chatbot, WhatsApp, WCF : 0 exécution).

## Routage des demandes du chat : documents et mots coupés (correctif 45, 04/11)

- constat de Cyril : demande 110 (chat, Kiloutou, compresseur neuf ME30, « documents réglementaires manquants :
  déclaration de conformité, notice ou certificat ») partie à la compta ; « la compta c'est facture, avoir ; les
  documents (notice, certificat) vont à l'équipe équipement » ;
- cause : `ma_chat_service` cherchait des morceaux de mots (`str_contains`) quand Claire classe la demande « autre » :
  « réglementaires » contient « règlement », « savoir » contient « avoir », « sav » est dans « savoir ». Sur les 55
  demandes du chat, 3 étaient parties à tort à la compta : 110 (Kiloutou), 77 (colis reçu « sans savoir » à qui il
  est destiné), 45 (intervention avant un contrôle réglementaire) ;
- correctif 45 (lib.php) :
  - mots entiers seulement ; compta = facture, règlement, paiement, virement, impayé, échéancier, avoir comme nom
    (« un / mon / votre / l'avoir », « avoirs », « demande d'avoir ») — « les avoir » (verbe) ne compte pas ;
  - `ma_demande_documents()` : notice, mode d'emploi, certificat, déclaration (CE) de conformité, documents
    réglementaires / techniques, documentation, fiche technique, dossier technique, PV d'épreuve → service commerce,
    nature « Équipement : commande / livraison » (chat et e-mails) ;
  - « colis » ajouté aux mots du commerce ;
  - marque déduite du modèle : gammes Mauguière à piston ME, MT, MN, MPS, MF suivies d'un nombre (« ME30 », « MT 50 »),
    seulement si aucune marque n'est dite (« Metabo ME30 » reste « autre marque ») ;
- vérifié avec le vrai tableau de routage : Kiloutou ME30 → « Équipement : commande / livraison — Mauguière → AIM
  commandes » (commandes.materiel@) ; notice d'un RLR → AIM commandes ; sans marque reconnaissable → repli commerce
  (Stéphanie Leblanc) ; 12 cas types (facture, avoir, « savoir le prix », panne, notice, réglementation, RH) corrects.

## Documents de pièces et consigne du chatbot (correctif 46 + Claire chat, 04/11)

- précision de Cyril : « si c'est notice pièces, vue éclatée, dans ce cas c'est pour les pièces » ;
- correctif 46 (lib.php 2026-11-04b, remplace le 45 qui n'avait pas été mis en ligne) :
  - `ma_demande_doc_pieces()` : vue éclatée, nomenclature, notice / liste / catalogue / plan de pièces (détachées,
    de rechange) → nature « Devis pièces » (équipe pièces, CTS devis) ;
  - `ma_nature_documents()` : documents de pièces → `devis_pieces`, autres documents d'une machine →
    `commande_equipement` ; utilisée pour le chat (quand Claire n'a pas donné de nature précise) et pour les e-mails ;
  - vérifié : vue éclatée RLR 50, notice pièces MAVD 151, pièces détachées ME30, nomenclature d'un sécheur → CTS
    devis ; notice d'utilisation, certificat CE → AIM commandes ; « kit 4000 h » et « devis avec fiche technique »
    gardent leur routage habituel ;
- question de Cyril : « c'est pas l'agent Make qui détermine ? » — si : c'est l'agent du chatbot (scénario 9295374)
  qui choisit la catégorie et la nature. Sa consigne disait « `autre` : documentation, question générale », donc il
  laissait la plateforme deviner, et la plateforme se trompait (correctif 45/46). Consigne corrigée le 04/11 :
  - documents d'une machine (notice d'utilisation, certificat, déclaration de conformité, documents réglementaires,
    fiche technique) → catégorie `equipement`, nature `commande_equipement` ;
  - documents de pièces (vue éclatée, nomenclature, notice ou liste de pièces détachées) → catégorie `pieces`,
    nature `devis_pieces` ;
  - « un document n'est jamais `finance` » (règle de priorité 3) ; Claire demande aussi marque et modèle pour un
    document ;
  - seule la consigne a changé (blueprint relu après envoi : identique au fichier, scénario toujours actif) ;
- la plateforme garde son filet de sécurité si l'agent se trompe ou répond « autre ».

## Boucle d'e-mails du 05/11 (avis de non-remise) — Claire ADV v12 + correctif 47

- constat de Cyril : dizaines d'e-mails « [ESCALADE Claire ADV] Undeliverable: Multiair — Demande n° … enregistrée »
  et « Demande toujours en cours » entre 16:30 et 16:33 ;
- cause : l'accusé de réception de la demande 114 (appel, adresse e-mail chaelin@compresseur-air.com) a rebondi.
  L'avis de non-remise de postmaster@acs-nantes.com est arrivé dans service.clients@ ; le filtre de Claire ADV
  n'écartait que le **nom** « Postmaster » (et en respectant la casse), pas l'**adresse** postmaster@. L'avis est donc
  devenu une demande, dont l'accusé a rebondi à son tour : demandes 115 à 119 (une toutes les 12 secondes) ;
  le même cas s'était déjà produit le 13/10 (demande 95, postmaster@onevirtualworkspace.com) ;
- arrêt : scénario Claire ADV désactivé à 16:33, file d'attente du mailhook vide (aucun e-mail client perdu) ;
- Claire ADV v12 (seul le filtre après le mailhook change, relu après envoi, réactivé à 16:39) — sont écartés :
  - expéditeur postmaster@… ou mailer-daemon, nom « Mail Delivery … » (sans tenir compte de la casse) ;
  - en-tête Auto-Submitted « auto-… » (avant : seulement auto-generated ; maintenant aussi les réponses d'absence) ;
  - message de type multipart/report (avis de non-remise normalisé) ;
  - objet qui commence par Undeliverable, Undelivered, Non remis, Non distribué, Delivery Status Notification,
    Mail delivery failed, Returned mail, Failure notice, Échec de la remise… (« Re: Multiair — Demande n° 37 »,
    « Colis non remis, commande 4512 » restent traités) ;
- correctif 47 (lib.php 2026-11-05a + api.php ; contient le 46) : filet de sécurité côté plateforme, même si Make
  laisse passer :
  - `ma_email_rebond()` : avis de non-remise et réponses automatiques (adresse système, nom, objet) → l'e-mail est
    gardé pour trace (statut « traité », commentaire), mais pas de demande, pas de réponse au client, pas d'e-mail
    d'escalade (`envoyer_au_client` vide, `ignore = rebond`) ;
  - `ma_email_sans_reponse()` : jamais d'accusé à postmaster@, mailer-daemon, noreply@, ne-pas-repondre@… ;
  - au plus 3 e-mails d'accusé par heure à une même adresse ; au-delà, l'historique de la demande indique
    « e-mail non envoyé : déjà 3 e-mails à cette adresse en une heure » ;
  - testé sur la copie locale : 17 cas de détection, rebond ignoré, vrai client inchangé, plafond appliqué à partir
    du 4e accusé.

## Répondre au client depuis la plateforme (correctif 48, 05/11)

- demande de Cyril : « pouvoir répondre directement depuis la plateforme pour gagner du temps ; ça répond depuis
  l'adresse e-mail générique, et l'e-mail de la personne qui répond en copie » ;
- page d'une demande : bouton « Répondre au client » (si la demande a une adresse e-mail), panneau avec le texte ;
- `ma_rep_repondre_client()` + route `POST rep/demandes/{id}/repondre` (compte connecté obligatoire, mêmes droits que
  les autres actions) :
  - envoi par le scénario Make « Répondeur IA — Suivi client » (9885724), donc depuis l'adresse générique
    (compte d'envoi service.clients@), la personne connectée en copie ;
  - objet « Re: <objet de l'e-mail d'origine> — demande n° X » (sinon « Votre demande n° X — Multiair France »),
    dans le fil de l'e-mail d'origine (In-Reply-To / References) ;
  - signature : nom, fonction, standard — jamais de numéro personnel ; message du client cité en dessous ;
  - historique : événement « Réponse au client » (texte, destinataires, copie) ; une demande « à traiter » passe
    « prise en charge » par la personne, sans second e-mail au client ; compte comme action pour les relances
    internes 24 h / 48 h ;
  - refus : pas d'adresse, adresse système / « ne pas répondre », envoi Make en échec (message à l'écran) ;
- réponse du client : l'objet garde « demande n° X », l'e-mail revient sur la même demande :
  - nouveau mode « reponse » de `ma_rep_relancer()` dès que l'équipe a déjà répondu depuis la plateforme :
    événement « Message du client » avec son texte (sans la citation), e-mail « RÉPONSE DU CLIENT — demande n° X »
    à la personne qui suit la demande et aux destinataires, pas de SMS, pas de « toujours en cours » au client,
    pas de réouverture automatique d'une demande traitée (l'e-mail le signale), compteur de relances inchangé ;
  - Claire ADV ne répond pas et n'escalade pas (`envoyer_au_client` vide, `ignore = conversation`), l'e-mail est
    rangé « traité » dans l'onglet E-mails ;
- Make 9885724 : copie (`cc`, liste séparée par des virgules), In-Reply-To et References ajoutés au module
  « E-mail au client » ; vides pour les autres envois, qui ne changent pas ;
- testé sur la copie locale avec un faux webhook : e-mail client → réponse de Cyril (objet, copie, fil, prise en
  charge) → réponse du client (rattachée, Claire muette, aucun e-mail au client, équipe prévenue) ;
- pas encore sur la page reçue par lien (boîtes partagées sans compte) : à ajouter si besoin.

## Démarchages de fournisseurs : à Cyril seul (correctif 49, 05/11)

- constat : demande 113 (Rudy Varenne, prestataire de tableaux de bord Excel / Power Query) partie au SAV, à Julien
  Jardin avec un SMS, parce que le texte contient « maintenance » et « interventions » ; décision de Cyril : « que à moi » ;
- `ma_demarchage()` : une formule de fin de démarchage (« je n'insisterai pas », « si ce sujet n'est pas pertinent »,
  « pas le bon interlocuteur », désinscription / unsubscribe) suffit ; sinon au moins deux tournures de prestataire
  différentes (« je réalise », « mission courte », « au forfait », « cas d'usage », « Power BI / Query », « notre
  agence », « SEO », « échange de 15 min », « audit gratuit »…) ;
- e-mail reconnu comme démarchage : service « autre » → responsable des sujets indéterminés (paramètre
  resp_indetermine = Cyril), pas de SMS (réservé au SAV), pas d'accusé au démarcheur, Claire ne répond pas et
  n'escalade pas (`ignore = demarchage`), l'e-mail est rangé « traité » dans l'onglet E-mails ; le résumé de la
  demande commence par « Démarchage commercial d'un fournisseur » ;
- vérifié sur l'historique de production (38 e-mails, 120 demandes) : seuls 113 et 105 (Sunhi-mach, offre de
  compresseurs avec « unsubscribe ») sont reconnus ; aucun vrai client ;
- demande 113 transférée à Cyril le 05/11 (transfert de la plateforme, historique tenu, plus de SMS).

## Schémas électriques → Devis acquisitions (correctif 50, 05/11)

- décision de Cyril : « le schéma électrique : devis acquisition » (exemple : demande 111, BTB industrie, schéma
  électrique d'un PXR55A, partie à CTS devis) ;
- nouvelle nature « Schéma électrique » (`schema_electrique`) : schéma électrique, schéma de câblage, plan
  électrique, câblage électrique (`ma_demande_schema_electrique()`) ; elle passe avant la nature donnée par Claire
  (le chatbot avait classé la 111 en « pièces ») ; « schéma des pièces » reste aux pièces ; une panne reste au SAV ;
  ajoutée même si la liste des natures a été personnalisée ;
- tableau Commerce (« Qui reçoit quoi ») : ligne « Schéma électrique — toutes marques », comme la ligne OVITY / FITEC ;
  règle n° 96 ; le testeur propose aussi cette nature ;
- mise en place unique au premier chargement après dépôt (paramètre `rep_routage_schemas`) : la ligne est réglée
  sur la boîte Devis acquisitions ; vérifié sur les 26 règles de production : aucune ne change, une seule ajoutée ;
  ensuite, c'est le tableau qui décide (modifiable par Cyril) ;
- e-mails : une demande de document (notice, certificat, schéma…) est une demande commerciale si ce n'est ni une
  panne ni de la compta ;
- testé : 111, plan électrique Mauguière, schéma de câblage → Devis acquisitions ; notice → AIM commandes, vue
  éclatée et schéma des pièces → CTS devis, devis compresseur → Devis matériel neuf, panne + schéma → RSO ;
- demande 111 transférée à Devis acquisitions le 05/11 (elle était encore « à traiter » chez CTS devis).

## Connexion par lien e-mail pour tous, accès des boîtes partagées (correctif 51, 06/11)

- demande de Cyril : ouvrir l'accès à chaque personne interne, y compris les boîtes partagées lues par plusieurs
  personnes (ex. Devis acquisitions) ; connexion simple ; chacun ne voit que les demandes de son service ou de sa
  boîte, seuls les responsables (direction) voient tout ; « on peut faire pareil pour tout le monde, pour éviter
  d'utiliser des mots de passe ? » — « même les adresses perso » ;
- choix validés : lien reçu par e-mail ; une boîte ne voit que ses demandes ; toutes les boîtes ;
- connexion (index.php) : on saisit son adresse (personnelle ou de la boîte) → `POST auth/lien` → e-mail
  « Multiair — Votre lien de connexion » envoyé par le scénario de suivi (même réponse si l'adresse est inconnue,
  un lien par minute au plus) ; le lien ouvre `compte.php?c=…` qui demande un clic « Me connecter » (les antivirus
  de messagerie qui ouvrent les liens ne le consomment pas) ; lien valable 30 min, une fois ; le mot de passe reste
  possible (« Se connecter avec un mot de passe ») pour ceux qui en ont un et pour l'accès de secours de config.php ;
- invitation depuis « Équipe et accès » : bouton « Envoyer un lien de connexion » (lien valable 7 jours) ;
- sessions : rangées dans data/sessions (fermé au web comme la base), durée de vie = session_days (30 jours) ;
  au premier chargement après dépôt, tout le monde est déconnecté une fois (les anciennes sessions étaient ailleurs) ;
- nouvel accès « Ses demandes seulement » (`boite`) : demandes dont l'adresse est destinataire (dest_to / dest_cc),
  ou dont la boîte est le destinataire ou la personne qui l'a prise ; une demande transférée ailleurs n'est plus
  visible ; pas de fiches d'appel ni de conversations WhatsApp ; fiche client limitée à ses demandes ; pas de
  réglages ; donné une fois à toutes les boîtes actives qui ont une adresse (paramètre `acces_boites`) ;
- les services (SAV, finance, RH, commerce) gardent les demandes de leur service ; administrateurs : tout ;
- testé sur la copie locale : lien pour une adresse inconnue → rien d'envoyé ; deux demandes en une minute → un seul
  e-mail ; GET du lien → page « Me connecter », rien de consommé ; clic → connecté ; lien réutilisé → « Lien expiré » ;
  Devis acquisitions voit sa demande (schéma électrique), pas la notice partie à AIM commandes (403), ni les fiches
  d'appel, ni les réglages ; prise en charge et réponse au client depuis la boîte (copie à la boîte) ; adresse
  personnelle de la direction → connectée, voit tout.
- correctif 52 (06/11) : « si j'ajoute une nouvelle adresse, je valide, il reçoit un e-mail pour se connecter ? » —
  oui désormais : dans « Équipe et accès », enregistrer une personne ou une boîte avec un accès (ou changer l'adresse
  d'un compte qui en a un) envoie tout seul l'e-mail « Votre accès à la plateforme » avec un lien valable 7 jours ;
  une simple modification (nom, fonction) n'envoie rien ; si l'e-mail ne part pas, le lien s'affiche pour être
  transmis ; une adresse ne peut servir d'identifiant qu'à un seul compte (boîtes et RH comprises) ; accès retiré →
  lien en cours annulé.
- correctif 53 (06/11) : « je peux voir combien de personnes sont connectées par e-mail ? quand il y en a
  plusieurs ça m'intéresse » :
  - table `rep_connexions` (schema.sql) : une ligne par connexion — compte, prénom (facultatif), appareil
    (« Windows · Edge », « iPhone · Safari », sans adresse IP), lien ou mot de passe, connecté le, vu le,
    déconnecté le / par qui ; « vu » mis à jour au plus toutes les 5 minutes ;
  - boîte partagée : la page du lien demande le prénom (facultatif, retenu sur l'appareil) ;
  - « Équipe et accès » : « 2 appareils : Cécile, Bruno » dans la liste quand un compte est ouvert sur plusieurs
    appareils ; dans la fiche, « Appareils connectés » avec qui, quel appareil, depuis quand, dernière activité, et
    « Déconnecter » (un appareil ou tous) — l'appareil est déconnecté à sa prochaine action ;
  - testé : deux connexions à Devis acquisitions (Cécile sur Windows, Bruno sur iPhone) → « 2 appareils » ;
    Bruno déconnecté par l'administrateur → refusé (401), Cécile continue ; déconnexion de Cécile → 0 appareil.

## Transfert : les anciens destinataires sont prévenus (correctif 54, 06/11)

- demande de Cyril : quand une demande envoyée à un service est transférée (par la plateforme ou par quelqu'un),
  prévenir par e-mail le service qui l'avait reçue qu'elle est prise par quelqu'un d'autre ;
- `ma_rep_prevenir_anciens()`, appelée à chaque transfert : e-mail « Pour information — demande n° X transférée à Y »
  aux anciens destinataires (À et copie) et à la personne qui l'avait prise ; ni au nouveau destinataire, ni à celui
  qui a transféré ; un e-mail par adresse ; contenu : à qui, par qui, quand, « vous n'avez rien à faire », message du
  transfert, client / matériel / objet ; pas de bouton vers la demande (elle n'est plus chez eux) ;
- historique : « Anciens destinataires prévenus du transfert : … » (famille Envois) ;
- testé : transfert de Devis acquisitions vers CTS devis par l'administrateur → Devis acquisitions prévenue ;
  transfert fait par CTS devis elle-même → rien à elle-même.
- correctif 55 (06/11) : « préviens aussi les autres à la prise en charge » — `ma_rep_prevenir_prise()` : quand une
  demande « à traiter » est prise en charge (plateforme, page reçue par lien, ou réponse au client), e-mail
  « Pour information — demande n° X prise en charge par Y » aux autres destinataires (À et copie), pas à celui qui la
  prend ; rouvrir une demande traitée n'envoie rien ; historique « Autres destinataires prévenus de la prise en
  charge » ; testé : urgence SAV envoyée au RSO avec Julien en copie, prise par Julien → le RSO est prévenu.

## Transfert à quelqu'un sans compte : même suivi (correctif 56, 09/11)

- constat de Cyril : demande 122 (MTM I, BK 75) transférée à un vendeur, cedric.beranger@airwco.com, « je l'ai juste
  transférée, pas traitée » — elle était close : la case « Marquer la demande traitée ici » était cochée d'office pour
  toute adresse saisie à la main ; souhait : que la personne, sans aller sur la plateforme, puisse valider la demande
  avec le même suivi ;
- c'était déjà possible par le lien de l'e-mail de transfert (page sans mot de passe : prise en charge, rappel,
  traitée, note, pièces ; client prévenu à chaque étape ; relances internes 24 h / 48 h à son adresse), sauf quand la
  demande est close au transfert ;
- correctif 56 :
  - case « traitée ici » décochée par défaut pour une adresse de la maison (domaines internes), cochée seulement pour
    une adresse extérieure ; texte d'aide : il reçoit un lien pour suivre la demande sans compte ;
  - `ma_rep_prevenir_transfereur()` : celui qui a transféré reçoit « Demande n° X prise en charge par … » puis
    « … traitée par … » (avec un bouton vers la demande) ;
  - page reçue par lien : nom proposé d'après l'adresse (cedric.beranger@ → « Cedric Beranger ») ;
  - `ma_email_de()` : la personne hors équipe qui prend la demande ne reçoit pas l'information sur sa propre prise
    en charge ;
- testé : transfert à cedric.beranger@ (case décochée) → reste « à traiter », Cédric reçoit le lien ; anciens
  destinataires (Julien Jardin, Marien Guirauton) prévenus ; prise en charge puis « traitée » par Cédric depuis son
  lien → client prévenu, Cyril prévenu les deux fois ; adresse extérieure → case cochée ;
- demande 122 : à remettre « à traiter » (refus de modifier la production sans accord explicite) — Cyril peut la
  retransférer à Cédric en décochant la case, ou Cédric cliquer « Rouvrir la demande » sur sa page.

## Corriger une demande depuis sa page (correctif 57, 09/11)

- constat de Cyril : demande 124, « Alkia Air Solutions » au lieu de « Dalkia » (mal entendu au téléphone) ; aucun
  moyen de corriger la société sur la demande (seule la fiche client avait « Corriger », sans effet sur la demande) ;
- bouton « Corriger » (administrateurs) dans « Client à rappeler » : société, contact, téléphone, e-mail, code postal
  du site, marque, modèle, n° de série ; case « Corriger aussi la fiche client » (cochée) : société, contact,
  téléphone, e-mail et code postal passent sur la fiche, protégés contre les demandes suivantes ;
- serveur : téléphone remis au format 33…, département déduit du code postal ; historique « Informations
  modifiées : … » ; le client n'est pas prévenu ;
- vérifié sur la 124 : Ludivine Boquet n'a envoyé aucun message WhatsApp (ni dans les 10 minutes, ni après) ; elle
  a reçu la confirmation « Demande n° 124 enregistrée » sur WhatsApp ;
- testé sur la copie locale : société et téléphone corrigés sur la demande et sur la fiche client, historique tenu.

## WhatsApp aux vendeurs lors d'un transfert (correctif 58, 09/11)

- demande de Cyril : un vendeur sur la route (ex. Cédric Béranger) reçoit la demande sur WhatsApp et la valide ;
- règle Meta : écrire en premier à quelqu'un hors du créneau de 24 h exige un modèle approuvé ; modèle créé par
  Cyril le 09/11 dans WhatsApp Manager : `multiair_demande_equipe` (Utilité, français) — « Nouvelle demande Multiair
  n° {{1}} : {{2}} — {{3}}. Ouvrez-la pour la prendre en charge ou la marquer traitée. », pied « Multiair —
  plateforme des demandes », bouton URL dynamique « Ouvrir la demande » → demande.php?t={{1}} ; statut au 09/11 :
  en cours d'examen ;
- plateforme : `ma_rep_whatsapp_equipe()` ; au transfert vers une personne qui a un portable (fiche « Équipe et
  accès », ou champ « Son portable » pour une adresse saisie à la main), webhook de suivi `equipe_whatsapp` avec
  wa_to, wa_modele, wa_p1 (n°), wa_p2 (client), wa_p3 (matériel — objet), wa_url (jeton de la page) ; pas pour une
  demande close au transfert ; pas si un SMS SAV part déjà ; historique « WhatsApp → 06 … » ;
- interrupteur « WhatsApp aux vendeurs » dans « Équipe et accès » (paramètre rep_whatsapp_equipe, coupé par défaut) ;
- Make 9885724 : 3e route « WhatsApp à l'équipe (modèle) » (filtre evenement = equipe_whatsapp), envoi du modèle par
  l'API WhatsApp Cloud, erreur ignorée (l'e-mail part de toute façon) ; les deux routes existantes inchangées ;
- validation : bouton « Ouvrir la demande » → page mobile sans mot de passe (prise en charge, rappel, traitée) ;
  valider directement dans WhatsApp (boutons de réponse) non fait : il faudrait toucher au scénario qui reçoit les
  messages WhatsApp des clients ;
- testé sur la copie locale : transfert à une fiche avec portable → WhatsApp + e-mail ; adresse saisie + portable →
  WhatsApp ; SAV → SMS seul ; interrupteur coupé → rien ;
- 09/11 : modèle approuvé (Active), correctif déposé, interrupteur coché, portable de Cyril renseigné ; reste le
  test réel (transfert d'une demande à Cyril) et la fiche de Cédric Béranger à créer.

## Vendeur du secteur proposé au transfert (correctif 59, 10/11)

- question de Cyril : une liste des vendeurs avec leurs départements ; choix retenu : rien d'automatique, le vendeur
  du département du client est proposé en tête de « Transférer à » (pas de choix d'office) ;
- fiche « Équipe et accès » : le champ « Départements couverts » s'affiche aussi pour le service Commerce (avant :
  RSO et CTA seulement) ; pour un vendeur, rôle « Membre », il ne change rien à l'envoi automatique des demandes ;
- transfert : groupe « Secteur du client (département 44) » en tête de la liste, vendeurs du Commerce d'abord puis
  RSO/CTA qui couvrent ce département, et la ligne « Client dans le 44 : … couvre ce secteur » ; département pris sur
  la demande, sinon déduit du code postal, sinon celui de la fiche client ; rien si inconnu ;
- api `equipe` (lecture par un service) : renvoie aussi `departements` (jamais les portables) ;
- testé sur la copie locale : demande en 44300 → Cédric (Commerce, 44/49/85) puis le RSO du 44 en tête ; demande
  sans code postal → liste inchangée ; champ départements visible pour Commerce, RSO, CTA, caché sinon.

## Schémas et notices → Devis acquisitions ; SPRX reconnu (correctif 60, 10/11)

- décision de Cyril : « un schéma électrique, notice d'utilisation, notice des pièces : devis acquisition » ;
  « SPRX est une marque pour les compresseurs SPIRALE pour Worthington Creyssensac et Mauguière » ;
- `ma_demande_doc_acquisitions()` : schéma électrique (ou de câblage, plan électrique), notice (d'utilisation,
  d'instructions, de pièces), mode d'emploi, manuel d'utilisation / d'entretien → nature `schema_electrique`
  (libellé « Schéma électrique, notices »), donc boîte Devis acquisitions (règle 96) ; vue éclatée, nomenclature,
  liste de pièces restent à l'équipe pièces ; une notice citée dans un devis ou une commande (« livré avec sa
  notice ») ne compte pas ;
- demande classée SAV : part aussi à Devis acquisitions (la demande devient commerciale) quand le document est bien
  demandé (« pouvez-vous m'envoyer… », « besoin de la notice », objet « Schéma électrique… ») ; reste au SAV pour une
  urgence (production arrêtée) et pour « j'ai suivi la notice, il ne démarre plus » ;
- SPRX : mot-clé de la marque Worthington Creyssensac (routage identique à Mauguière, commerce comme SAV) ; dans les
  e-mails, marque notée « SPRX (Worthington Creyssensac / Mauguière) » ; « Mauguière SPRX » reste Mauguière ;
- migration unique `rep_listes_sprx` : ajoute « sprx » et le nouveau libellé dans les listes déjà enregistrées,
  renomme la règle 96 ;
- testé sur la copie locale : 11 phrases (commerce et SAV, urgence, notice citée dans un devis, panne avec notice),
  création d'une demande SAV « schéma électrique » → enregistrée Commerce, Devis acquisitions ; e-mails SPRX.

## Images collées dans la réponse au client (correctif 61, 12/11)

- demande de Cyril : coller une capture d'écran dans « Répondre au client » ;
- page : Ctrl+V d'une image dans le texte (ou glisser-déposer, ou « Ajouter une image ») → repère « [Image 1] » à
  l'endroit du curseur et miniature sous le texte (× pour la retirer) ; PNG, JPEG, GIF, WebP ; 10 images, 8 Mo
  chacune, 20 Mo en tout ; une grande photo est réduite (2 200 px, JPEG) avant l'envoi, une capture reste telle quelle ;
- serveur : `ma_rep_images_reponse()` vérifie que ce sont de vraies images ; elles sont enregistrées sur la demande
  (pièces jointes, source `reponse`, « envoyée au client par … ») ; l'e-mail les montre à l'endroit du repère
  (600 px de large au plus) avec « Voir l'image en grand » ; si l'e-mail ne part pas, les images sont retirées ;
- lien des images : `suivi.php?c=<lien du client>&image=<n°>` ; ne sert que les images envoyées à ce client ;
- Make 9885724 (12/11) : la route « E-mail du client » ne prend plus que les e-mails sans image (filtre `pieces`
  absent) ; nouvelle route « E-mail du client avec images » : chaque image (`pieces[].url`) est téléchargée depuis
  la plateforme et jointe à l'e-mail (itérateur → HTTP « Get a file » → agrégateur vers les pièces jointes → e-mail,
  même compte, même objet, même copie) ; les e-mails sans image ne changent pas ;
- testé sur la copie locale (webhook simulé) : capture collée au milieu du texte + image ajoutée par le bouton →
  e-mail avec les deux images à leur place, 2 pièces jointes enregistrées, lien d'image 200 avec le bon lien client,
  404 sinon ; historique « Réponse envoyée au client — … — 2 images ».

## Mot de passe réservé aux administrateurs (correctif 62, 17/11)

- décision de Cyril : « juste email et mot de passe pour les admin » ; tous les autres comptes (service, boîtes
  partagées) se connectent par le lien reçu par e-mail ; les clients ne sont pas concernés (pas de compte) ;
- connexion par mot de passe : comptes `admin` seulement (et l'identifiant de secours de config.php) ; un compte non
  administrateur qui tape son bon mot de passe est invité à demander son lien (message vu par lui seul) ;
- « mot de passe oublié » et page de choix du mot de passe (compte.php?j=) : administrateurs seulement ;
- sessions déjà ouvertes par mot de passe par un non-administrateur : fermées à la requête suivante (motif noté
  dans « Appareils connectés ») ; un administrateur qui perd ce rôle est aussi déconnecté ;
- page de connexion : « Administrateur : se connecter avec un mot de passe » ;
- au 17/11, 7 comptes avaient un mot de passe, dont 2 administrateurs (Cyril Mortier, Marco Carraro) ; les 5 autres
  passent au lien e-mail ;
- testé sur la copie locale : admin → connecté ; SAV avec bon mot de passe → message « réservé aux administrateurs » ;
  mauvais mot de passe ou inconnu → « E-mail ou mot de passe incorrect » ; session admin rétrogradée → fermée.

## Lien d'équipe valable 30 jours après traitement (correctif 63, 17/11)

- décision de Cyril : le lien envoyé à l'équipe avec chaque demande (demande.php?t=…, aussi celui des transferts à
  une personne sans compte et du bouton WhatsApp) cesse de marcher 30 jours après que la demande est traitée ;
  la clé API Make est gardée telle quelle ; le lien du client (suivi.php) ne change pas ;
- `ma_lien_interne_expire()` : demande traitée depuis plus de `lien_interne_jours` jours (30 par défaut ; date de
  traitement, sinon de création) ; rouverte ou retransférée, elle n'est plus « traitée » : le lien remarche ;
- page « Lien expiré » (n° de la demande, bouton vers la plateforme) ; ni actions ni pièces jointes ; une personne
  connectée à la plateforme est envoyée directement sur la demande ;
- testé sur la copie locale : en cours → ouverte ; traitée il y a 5 jours → ouverte ; traitée il y a 31 jours →
  « Lien expiré », pièce jointe non servie.

## Titre court des demandes, lien de connexion à toute l'équipe (correctif 64, 18/11)

- titre de la page d'une demande (et lignes des listes) : objet de l'e-mail d'origine sans « RE: », sinon le début du
  problème ou du besoin, coupé sur un mot vers 90 caractères (ex. n° 131 : « Mabeo Industries — Demande de prix et
  délai / marché 2027 » au lieu de tout l'e-mail et de la signature) ;
- « Problème » et « Besoin » : liens de signature retirés à l'affichage (<https://…>, [https://…], lien coupé en fin) ;
- « Équipe et accès » : bouton « Envoyer le lien à toute l'équipe » → lien de connexion (invitation, 7 jours) à toutes
  les personnes et boîtes qui ont un accès, ou seulement à celles qui ne se sont jamais connectées ; route
  `POST equipe/inviter-tous` (administrateurs) ; résultat : nombre envoyé et adresses non parties ;
- testé sur la copie locale : titre de la n° 131 reproduit ; 14 liens envoyés aux jamais connectés (webhook simulé).

## Pièces jointes ignorées par l'analyse des devis : « info », plus « erreur » (correctif 65, 18/11)

- les « 13 erreur(s) 7 j » de la carte CSO devis étaient toutes `piece_jointe_non_exploitable` : PDF joints aux e-mails
  de devis qui ne sont pas un devis Multiair (listes de pièces Mauguière/Worthington, notice, bon de commande client) ;
  le scénario les ignore, et le devis lui-même est bien enregistré (vérifié le 18/11 : offres 987413759, 987410094,
  987413020, 987412599, 987410058, 987410106 présentes ; 987356284 / E2MI : seul le bon de commande du client était joint) ;
- api `log` : ce type est noté « info » même si Make l'envoie en « erreur » ; migration unique `log_pj_info` pour
  les lignes déjà enregistrées ; la carte ne compte plus que les vraies erreurs ;
- testé sur la copie locale : ancienne ligne repassée en « info », nouvelle ligne reçue en « erreur » enregistrée en « info ».

## N° de demande visible, recherche par n° (correctif 66, 18/11)

- liste « Demandes » : 1re colonne « N° · REÇUE » (n° en gras, date dessous, « il y a … » au survol) ; sur téléphone,
  « n° 93 · Société » ; accueil : n° sur chaque carte ;
- recherche : « 93 », « n° 93 », « n93 » ou « #93 » mettent la demande n° 93 en tête (les autres demandes qui
  contiennent 93 — département, téléphone — suivent) ; Entrée ouvre directement la demande n° 93 ;
- testé sur la copie locale : « n° 8 » → n° 8 en tête, Entrée → page de la demande n° 8 ; cartes de l'accueil numérotées.

## Boutons d'action en couleur et dans l'ordre du travail (correctif 67, 18/11)

- demande de Cyril : rendre visibles « prendre en charge », « fermer » et « répondre au client », dans l'ordre logique ;
- page d'une demande : Je la prends en charge (bleu marine, rouge si urgente) → Répondre au client (bleu) → Planifier
  un rappel → Transférer (blancs) → Marquer traitée (vert, en dernier) ; demande traitée : Rouvrir → Répondre ;
- « Traitée » en vert plein partout : page de la demande, cartes de l'accueil, page mobile de l'équipe (demande.php) ;
- testé sur la copie locale (demande à traiter et en cours, carte de l'accueil).

## « Je la prends » ouvre la demande (correctif 68, 18/11)

- accueil : « Je la prends » prend la demande en charge (client prévenu) puis ouvre sa page, pour répondre ou planifier
  un rappel tout de suite ; avant, la carte disparaissait de « À prendre » sans rien ouvrir ; en cas d'erreur, le
  bouton redevient cliquable ;
- testé sur la copie locale : clic sur « Je la prends » (n° 13) → page de la demande, statut « En cours ».

## Clients : ajouter, modifier, importer une liste (correctif 69, 19/11)

- demande de Cyril : voir la liste des clients, ajouter ou corriger e-mail et téléphone pour que Claire les
  reconnaisse au rappel, et importer une liste de futurs clients ;
- page « Clients » (administrateurs) : boutons « Ajouter un client » et « Importer une liste » ; crayon sur chaque
  ligne pour modifier la fiche sans l'ouvrir ; « Corriger » devient « Modifier » sur la fiche ; la liste montre aussi
  les fiches ajoutées ou importées sans demande (filtre « Ajoutés, pas encore de demande ») ;
- « Autres numéros » sur la fiche (colonne `rep_clients.autres_tels`, ajoutée toute seule au premier chargement,
  avec `source` = manuel | import) : Claire reconnaît le client sur chacun, et ses appels se rattachent à sa fiche ;
  à numéro égal, la fiche dont c'est le numéro principal l'emporte ;
- import : Excel (.xlsx, première feuille) ou CSV (; , ou tabulation, UTF-8 ou Windows), ou lignes collées depuis
  Excel ; titres approchants reconnus (Tél., Mobile, Raison sociale, CP, N° de série…) ; modèle à télécharger ;
  aperçu ligne par ligne avant d'enregistrer (nouvelle fiche, complétée, déjà à jour, ignorée et pourquoi) ;
  une fiche existante (même numéro ou même e-mail, même nom) est seulement complétée, sauf case « Remplacer » ;
  standard partagé avec un autre nom : fiche séparée ; machine (marque, modèle, n° de série) ajoutée au parc ;
- ce qui est saisi ou importé n'est plus écrasé par les demandes suivantes (`champs_corriges`) ;
- ajout à la main : si le numéro ou l'e-mail est déjà sur une fiche, proposition d'ouvrir celle-ci ou de créer
  quand même une fiche séparée ; une fiche sans demande peut être supprimée (sinon : Fusionner) ;
- testé sur la copie locale : import Excel (portable sans le 0, CP 1000 → 01000, deux numéros dans une case,
  doublon dans le fichier, ligne sans téléphone, numéro illisible), CSV Windows, lignes collées ; rejouer l'import →
  « déjà à jour » ; reconnaissance par le portable, le standard et un autre numéro ; demande entrante rattachée à la
  fiche importée sans écraser le nom ni la société ; ajout, doublon, modification, suppression ; affichage téléphone.

## Transférer depuis le lien d'équipe, « Voir comme » (correctif 70, 19/11)

- constat (Cyril : « les équipes qui reçoivent une information qui n'est pas pour eux ne peuvent pas la transférer ») :
  la page ouverte depuis l'e-mail ou le SMS (demande.php) n'avait pas de « Transférer » ; et sur la plateforme, un
  compte de service (SAV…) ne pouvait pas ouvrir une demande d'un autre service qui lui avait été envoyée à lui
  (« relève d'un autre service ») ;
- demande.php : « Pas pour moi : transférer à quelqu'un d'autre » (secteur du client, responsables de service,
  Finance, SAV, Commerce, RH, Direction, boîtes partagées, ou une autre adresse ; message facultatif) ; même lien pour
  la personne qui la reçoit ; client non prévenu ; transfert noté dans l'historique avec le nom de qui l'a fait ;
- plateforme : un compte de service voit aussi les demandes envoyées à son adresse (À, copie, destinataire, prise
  en charge), quel que soit leur service, et peut les prendre ou les transférer ; une fois transférée, elle quitte
  sa liste ;
- « Voir comme… » (administrateurs ; menu Réglages, page Équipe et accès, fiche d'une personne) : la plateforme
  exactement comme la voit une personne ou une boîte avec son adresse (menus, demandes, compteurs) ; lecture
  seule (toute action est refusée par le serveur) ; bandeau jaune « Revenir à mon compte » ; noté dans le journal ;
- une action qui échoue sans être rattrapée affiche désormais son message (au lieu de ne rien faire) ;
- testé sur la copie locale : transfert depuis demande.php (n° 10 → Finance, historique « Julien Jardin —
  Transférée à … »), sans destinataire → message ; voir comme Julien (SAV) : 8 demandes dont la n° 12 Commerce qui
  lui est envoyée, n° 8 refusée, actions refusées ; voir comme une boîte ; refus pour un admin ; retour ; compte SAV
  réel : ouvre et transfère la n° 12, qui disparaît de sa liste ; voir comme refusé à un non-admin ; affichage téléphone.

## E-mail d'origine visible, e-mails transférés bien lus (correctif 71, 25/11)

- constat (Cyril, demande n° 141 « Fwd: Demande offre ») : impossible de voir l'e-mail du client ; la demande ne
  recevait qu'un extrait de 600 caractères, coupé au premier « > » ou « De : » : un e-mail transféré (tout cité)
  donnait un extrait vide ; l'e-mail complet et la réponse de Claire étaient pourtant gardés (adv_demandes) ;
- page d'une demande et lien d'équipe (demande.php) : section « E-mail d'origine » (ou « E-mails du client (n) »
  pour une conversation) : expéditeur, date, objet, pièces jointes, texte complet (sans les « > » ni les liens de
  signature), et « Réponse de Claire ADV » avec son état (envoyée le…, à valider, pas envoyée) ; vaut aussi pour les
  demandes déjà reçues ;
- lecture des e-mails transférés (« Fwd: », « TR: », « Début du message réexpédié », Outlook « ____ De : ») : le
  message transféré devient le texte de la demande (besoin, problème, citation dans la réponse au client, filtre
  démarchage) ; une note au-dessus du transfert est gardée ; une réponse vide (« RE: » + pièce jointe) ne reprend
  pas notre propre message cité ;
- « valve, vanne, électrovanne » reconnues comme pièces détachées (n° 141 serait allée à CTS devis) ;
- objet d'une demande (titre, messages au client, WhatsApp de l'équipe, contexte de Claire) : une ligne de 120
  caractères au plus ; pour un e-mail, son objet sans RE:/TR:/Fwd: plutôt que « Bonjour, … » ;
- testé : extraction sur 6 formes d'e-mail (cas réel n° 141, Gmail, Outlook, transfert annoté, réponse, réponse
  vide) ; copie locale : e-mail de la n° 141 rejoué → besoin rempli, pièces détachées → CTS devis, section e-mail
  + réponse de Claire sur la page et sur le lien d'équipe, titre « Demande offre », téléphone sans débordement.

## Client connu : Claire ne fait plus reconfirmer son identité (correctif 72, 01/12)

- demande de Cyril : un client déjà connu (téléphone, prénom + nom, e-mail) n'a pas à revalider son identité à
  chaque appel ; on la valide au départ, et il corrige si besoin sur le récapitulatif WhatsApp (V3 met la fiche à jour) ;
- identité « validée » : fiche client avec prénom + nom et e-mail, et au moins une demande validée sur WhatsApp
  (source whatsapp_qualifie), ou une fiche saisie, corrigée ou importée par l'équipe ;
- contexte donné à Claire : portable → « ne la redemandez pas et ne la faites pas confirmer, reprenez ces
  informations telles quelles » ; ligne fixe → seulement « vous parlez bien à X ? » (un collègue peut appeler du
  standard) ; identité jamais validée ou sans e-mail → confirmation comme avant ;
- rappel (26/11) : panne WhatsApp due au moyen de paiement Meta (erreur 131042), réglée par Cyril ; V2 envoie bien
  le WhatsApp sur les branches urgentes (modules 41, 51, 61) ; le suivi « Demande n° … enregistrée » en texte libre
  reste refusé par Meta hors fenêtre de 24 h (erreur 131047), choix de Cyril de laisser ainsi ;
- testé (base locale neuve) : validé WhatsApp sur portable, importé sur portable, importé appelant du standard,
  jamais validé, validé sans e-mail, inconnu.

## Annulation par téléphone, accueil « Madame X, de la société Y » (correctif 73, 01/12)

- constat (demande n° 144, Madame De Costert, Airpro) : elle a rappelé Claire deux fois (26/11 15:51 et 15:52) pour
  annuler sa demande urgente ; rien n'a été enregistré : aucun moyen d'annuler par téléphone, l'appel ne laissait
  aucune trace et l'équipe n'était pas prévenue ;
- Claire, quand le client a une demande ouverte : « S'il appelle pour l'annuler : confirmez l'annulation, ne posez pas
  d'autre question, transmettez avec « Annulation de la demande n° X. » au début de resume » ;
- plateforme : une demande reçue avec « Annulation de la demande n° X » (même client : même numéro, e-mail ou fiche)
  ne crée rien ; la demande X est close (« Annulée par le client »), ceux qui l'ont reçue sont prévenus (e-mail
  « ANNULÉE PAR LE CLIENT », SMS pour le SAV), le client reçoit « Demande annulée » ; historique « Annulée par le
  client » ; un autre numéro ne peut pas annuler la demande d'un autre client ;
- accueil d'un client reconnu : « Bonjour Madame De Costert, de la société Airpro ! Ici Claire, de Multiair France.
  Que puis-je faire pour vous ? » ; ligne fixe : « … Je suis bien avec Madame De Costert, de la société Airpro ? » ;
  noms à particule gardés (« De Costert », « de La Fontaine ») ; ce premier message est rendu à VAPI
  (« assistant-request ») sans dépendre de rep_accueil_nom ; il faut que le numéro VAPI interroge la plateforme
  à chaque appel (aucune requête reçue depuis le 01/10) ;
- testé (base locale neuve) : demande urgente puis annulation → même demande close, e-mail équipe, message client,
  aucune nouvelle demande ; tentative sur la demande d'un autre client refusée ; premier message VAPI pour un
  portable connu, une ligne fixe connue, un inconnu.

## Retour de Madame de Coster : chiffres, civilité, complément par e-mail (correctif 74, 01/12)

- retour client (Airpro) : numéro de série lu « cent vingt mille huit cent douze » ; appelée « Monsieur » ; pas de
  récapitulatif WhatsApp (panne de paiement Meta, erreur 131042, réglée le 01/12) ; impossible de compléter sa
  demande en répondant à l'e-mail automatique ;
- Claire reçoit à chaque appel (connu ou inconnu) : numéros de série, références, numéros de pièce et de demande
  lus, répétés et relus caractère par caractère (« A, P, I, un, deux, zéro… ») ; les n° de série des machines connues
  lui sont donnés déjà espacés (« A P I 1 2 0 8 1 2 ») ; civilité de la fiche, ou « ne la devinez jamais à la voix » ;
- civilité : celle tapée devant le nom (« Madame de Costert ») l'emporte sur le champ Civilité ; à l'enregistrement
  d'une fiche, elle passe dans le champ (cas de la fiche corrigée par Cyril : nom « Madame… », champ resté « M ») ;
- e-mails automatiques au client : « Un complément, une photo ? Répondez simplement à cet e-mail » ; sa réponse sur
  une demande ouverte va à la personne qui la suit (« RÉPONSE DU CLIENT »), avec son texte, sans réponse automatique
  « toujours en cours » ;
- testé (base locale neuve) : diction de 5 codes, salutation et consigne pour la fiche de Madame de Costert,
  appelant inconnu, réponse e-mail à « Demande n° 1 enregistrée », correction de fiche via l'API.

## Numéros de série : diction naturelle, relecture pour confirmer (correctif 75, 01/12)

- Cyril préfère que Claire dise les numéros naturellement (« cent vingt mille… ») ; le vrai problème est la
  reconnaissance de ce que dit le client ; la consigne du correctif 74 (« caractère par caractère ») est remplacée :
  dites-les naturellement, relisez toujours au client un numéro de série, une référence ou un n° de pièce avant de le
  noter, et au moindre doute (lettres, zéros, nombre de chiffres) demandez-lui gentiment de le redire lentement, par
  petits groupes ; les n° de série des machines connues ne sont plus espacés ;
- le reste du correctif 74 est inchangé (civilité, complément par e-mail).

## Fichiers de tout type envoyés au client avec une réponse (correctif 76, 02/12)

- constat (demande 146, Airpro, 01/12 21:03) : Stéphanie répond « Veuillez trouver ci-joint la documentation
  demandée » par « Répondre au client », puis ajoute la notice (ZIP, 2 Mo) dans « Pièces jointes » de la demande ;
  le client écrit le lendemain « Je n'ai pas la pièce jointe » ; cause : « Répondre au client » (correctif du 12/11)
  n'acceptait que des images collées, et « Ajouter une pièce jointe » garde un fichier pour l'équipe sans l'envoyer ;
- demande de Cyril : « on doit pouvoir joindre tout type de fichier » ;
- « Répondre au client » : bouton « Joindre des fichiers » (tout type : PDF, ZIP, Word, Excel, plans DWG…), glisser-
  déposer sur le tiroir ; les images courantes collées ou choisies restent placées dans le texte ; les fichiers déjà
  sur la demande se cochent (« Fichiers déjà sur la demande — cochez ceux à envoyer ») ;
- sous chaque pièce jointe : bouton « Envoyer au client » (ou « Renvoyer au client ») qui ouvre la réponse avec ce
  fichier coché, et mention « Envoyée au client le … » ; aide sous « Ajouter une pièce jointe » (et sur la page reçue
  par lien) : une pièce ajoutée là reste interne à l'équipe ;
- garde-fou : un message qui parle de pièce jointe (« ci-joint », « PJ », « documents joints »…) sans aucun fichier
  demande confirmation avant l'envoi ;
- envoi : les nouveaux fichiers sont d'abord enregistrés sur la demande (même envoi que « Ajouter une pièce jointe »,
  donc gros fichiers acceptés, jusqu'à la limite du serveur), puis la réponse part avec leurs n° (`pieces` dans
  `POST rep/demandes/{id}/repondre`) ; un fichier enregistré n'est pas renvoyé si l'on réessaie ;
- e-mail au client : bloc « Fichiers joints » avec, pour chaque fichier, un lien de téléchargement par le lien de
  suivi du client (`suivi.php?c=…&piece=…`) ; ce lien ne donne que les fichiers envoyés à ce client (colonne
  `rep_pieces.envoye_client_at`, ajoutée automatiquement) ; jusqu'à 15 Mo en tout (paramètre `rep_reponse_pj_max_mo`)
  les fichiers sont aussi joints à l'e-mail par Make (`pieces[]` : nom et URL, route « E-mail du client avec images »,
  inchangée) ; au-delà, rien n'est joint (« Trop volumineux pour être joints : cliquez sur chaque nom ») ;
- historique : « Réponse envoyée au client — … — 2 fichiers : notice.zip, plan.dwg » ;
- Make : aucun changement (la route qui télécharge et joint `pieces[].url` sert aussi aux fichiers) ; à vérifier
  après mise en place par une réponse test avec un PDF vers une adresse interne ;
- les fichiers sont marqués envoyés AVANT l'appel à Make (Make les télécharge aussitôt) et démarqués si l'appel
  échoue ; les lectures de la fonction sont fermées tout de suite (sinon SQLite garde l'écriture ouverte pendant
  l'appel et le téléchargement attend : constaté en test, 6 s au lieu de 45 ms) ;
- testé (base locale neuve, faux webhook qui télécharge les fichiers dès l'appel, comme Make) : ZIP + DWG joints,
  téléchargés (200) et marqués envoyés, 18 Mo en liens seulement, fichier d'une autre demande refusé, fichier seul
  sans texte, image collée + fichier, Make injoignable (erreur, fichier non marqué), réponse vide refusée ; lien client :
  ZIP identique à l'octet, fichier d'une autre demande ou mauvais lien → 404 ; navigateur : avertissement
  « ci-joint », envoi d'un fichier Excel + ZIP coché, « Envoyer au client » coche le bon fichier, alerte au-delà de
  15 Mo, pas de débordement sur téléphone, aucune erreur JavaScript ; colonne ajoutée sur une base existante.

## Marques distribuées et marque prioritaire des distributeurs (correctif 77, 02/12)

- demande de Cyril : ajouter 13 distributeurs qui vont tester la solution (marque ABAC : compte, contact, portable,
  e-mail) pour qu'ils soient reconnus quand ils appellent, et savoir de quelle(s) marque(s) chaque distributeur est
  distributeur (Worthington Creyssensac, Mauguière, ABAC, Pneumatech), souvent avec une marque prioritaire ;
- fiche client : colonnes `marques_distribuees` (codes de la liste des marques, prioritaire en tête) et
  `marque_prioritaire` (ajoutées automatiquement) ; `ma_client_marques()` lit « ABAC, Worthington », « abac / mauguière »,
  « abac et pneumatech », une liste de codes… ; une seule marque = la prioritaire ; une prioritaire non cochée s'ajoute ;
  des marques renseignées font de la fiche un distributeur si le type est vide ;
- « Modifier » / « Ajouter un client » : cases « Marques distribuées » et liste « Marque prioritaire », visibles pour un
  distributeur ; repassé en client direct, les marques sont effacées ; saisies à la main = protégées ;
- liste des clients : pastilles de marques (★ = prioritaire), filtre « Distributeur ABAC / Worthington… / marque non
  renseignée », recherche par marque ; lien « Liste des distributeurs par marque et par commercial » vers Répondeur ›
  Distributeurs (l'ancien fichier de 882 distributeurs Worthington Creyssensac et Mauguière, avec vendeur) ;
- quand la fiche n'a pas de marques, celles du fichier des distributeurs (même compte, zéros de tête ignorés, même
  e-mail ou même téléphone) sont proposées en pointillés (« d'après la liste des distributeurs — à confirmer »), avec
  le vendeur ; rien n'est écrit tout seul ;
- demande : marques du client dans « Client à rappeler » ; Claire : « Appelant connu : …, Metaf (distributeur, compte
  0100285770, marques : ABAC) » (« ABAC (prioritaire), Mauguière » s'il en a plusieurs) ;
- import : colonnes « Marques distribuées » et « Marque prioritaire » reconnues (avant, « Marques… » était lu comme la
  marque de sa machine) ; modèle à télécharger mis à jour (« Marque machine ») ; un réimport « compléter » remplit les
  marques d'une fiche qui n'en a pas ;
- les 13 distributeurs : import en production refusé à Claude par le contrôle de sécurité (écriture en production) ;
  fichier prêt pour « Clients › Importer une liste », À FAIRE APRÈS la mise en place de ce correctif (sinon la colonne
  « Marques distribuées » créerait une machine ABAC) ; aperçu fait avant le refus : 13 nouvelles fiches, aucun doublon ;
  Berger : compte noté « 100282512 » dans le tableau, mis en « 0100282512 » comme les autres ;
- Brice Piquemoles, directeur commercial ABAC : à ajouter par Cyril dans « Équipe et accès » (rôle « Membre » : dans
  l'annuaire et dans « Transférer », sans changer le routage) ;
- testé (base locale neuve) : import du fichier réel (colonnes, 13 fiches ABAC, aucune machine inventée), 5 formes
  libres de marques, réimport « compléter », contexte de Claire (marque unique, plusieurs, d'après le fichier des
  distributeurs, appelant seulement dans ce fichier, client direct sans marques), API (prioritaire, prioritaire seule,
  retour en client direct), navigateur (pastilles, filtre, tiroir prérempli d'après le fichier, prioritaire automatique,
  demande, lien vers la liste, téléphone, aucune erreur JavaScript), colonnes ajoutées sur une base existante.

## Liste unique, reconnaissance par e-mail, marque déduite, marques gérées (correctif 78, 03/12)

Demandes de Cyril : voir tous les clients avec les vendeurs au même endroit ; qu'un client connu soit reconnu même
quand il appelle d'un autre numéro ; « si la marque n'est pas précisée, il faut essayer de la savoir » (36 demandes
sur 152 parties par défaut, dont 18 chez Stéphanie) ; les marques gérées par chaque personne de l'équipe (Brice
Piquemoles : ABAC seulement, d'autres plusieurs) ; « Qui reçoit quoi » clair.

- **Page Clients = liste unique** (administrateurs) : les fiches clients, plus les distributeurs du fichier
  (Répondeur › Distributeurs) qui n'ont pas de fiche, regroupés par société (même compte, sinon même e-mail), avec
  marques, commercial et contacts (`ma_distributeurs_fichier()`, clé `fichier` de `GET clients`) ; colonne
  « Commercial » ; filtres « Jamais en contact (fichier) », par marque, par commercial ; tri par nom ;
  « Exporter (Excel) » : CSV de la liste affichée (filtres compris, n° de compte gardés en texte) ; clic sur un
  distributeur du fichier : ses contacts, son commercial, « Créer sa fiche client » (préremplie, marques comprises) ;
- **Même e-mail, autre numéro** (`ma_client_rattacher`) : adresse personnelle (`ma_email_personnel()` : nom ou prénom
  dans la partie avant @, pas un mot générique comme sav, contact, direction…) et même personne → la demande va sur sa
  fiche et le numéro s'ajoute à ses « Autres numéros » (journal `client_numero_ajoute`) ; adresse de société →
  fiche séparée, comme avant ;
- **Pendant l'appel** : appelant inconnu → l'outil dit à Claire de le rappeler avec son e-mail une fois donné ;
  retrouvé par e-mail personnel → « c'est bien lui », pas de nouvelle salutation, identité non redemandée ;
  par adresse de société → « ne supposez pas que vous parlez à X, demandez-lui son nom » ; consigne VAPI facultative
  pour la description de l'outil : `docs/vapi/instructions_cowork_9.md` ;
- **Marque déduite** (`ma_rep_marque_deduite()`, dans `ma_rep_router`) quand elle n'est pas dite ou « inconnue » :
  marque ou gamme citée dans la demande ; client connu : au SAV sa machine (une seule marque), au commerce sa marque
  prioritaire de distributeur (fiche, sinon fichier des distributeurs), puis l'inverse ; nom de la société
  (« Pneumatech ») ; deux marques sans prioritaire → pas de déduction ; une autre marque dite (Kaeser) n'est pas
  remplacée ; la raison est notée (« Marque non précisée : ABAC déduite (le distributeur ne vend que cette marque) ») ;
- **Claire** : « Marque de la machine : demandez-la toujours… s'il ne la connaît pas, demandez ce qui est écrit sur
  la machine » ; distributeur d'une marque : « faites-lui confirmer que sa demande concerne ABAC » ; de plusieurs :
  « demandez pour quelle marque » ;
- **Marques gérées** (champ `marques` de l'équipe, déjà présent) : cases dans « Équipe et accès » pour tout le monde,
  pastilles dans la liste de l'équipe et dans « Qui reçoit quoi » ; dans « Transférer », groupe « Marque de la
  demande : ABAC » en tête et marques à côté de chaque nom ; elles ne filtrent l'envoi que pour un RSO ou un CTA
  (avant : pour tous les rôles, sans effet car aucune n'était remplie) ;
- **Qui reçoit quoi** : encadré « Comment une demande trouve son destinataire » (service, marque dite ou déduite,
  type, tableaux, sinon responsable du service avec son nom) ; cases sans boîte en orange, avec leur nombre et qui
  les reçoit (aujourd'hui 5 en commerce : Pneumatech commande d'équipement, « Marque non précisée » ×3, « Toute
  autre demande commerciale » → Stéphanie) ; « Tester » : marque « Non précisée », téléphone ou e-mail du client,
  société, « Autre demande commerciale » → la marque déduite s'affiche ;
- liste des clients : la colonne Canaux avait un style en ligne qui l'empêchait d'être masquée sur écran moyen
  (décalage de la dernière colonne) : corrigé ;
- non fait par Claude : Brice Piquemoles n'est pas dans l'équipe (écriture en production refusée à Claude) ;
- testé (base locale neuve) : 8 adresses personnelles / de société, rattachement (même e-mail perso + fixe → même
  fiche et numéro ajouté ; e-mail de société ou autre nom → fiche séparée), reconnaissance (inconnu, e-mail perso,
  e-mail de société, e-mail inconnu, consignes de marque), 11 cas de marque déduite, back-office avec marques toujours
  destinataire, fichier regroupé (5 lignes → 2 distributeurs, déjà client exclu) ; navigateur : liste unique, filtre
  commercial, export, fiche du fichier → création préremplie, marques gérées, Transférer, Qui reçoit quoi (encadré,
  5 cases orange, test Metaf sans marque → CTS commandes ABAC, « ABAC déduite »), téléphone, aucune erreur JavaScript ;
  tests du correctif 77 rejoués (20/20).

## Reste à faire

1. Supprimer le scénario 9771233 (clone inactif de Claire ADV avec un message de test en dur).
2. Sortir le jeton WhatsApp des blueprints (aujourd'hui en clair dans plusieurs scénarios).
