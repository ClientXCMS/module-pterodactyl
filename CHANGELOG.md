# Journal des modifications

Toutes les modifications notables du module Pterodactyl sont consignées ici.

Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et le projet adhère au [versionnage sémantique](https://semver.org/lang/fr/).

## [Non publié]

### Modifié

- La métadonnée de serveur `accept_unencrypted_connection` est réservée aux administrateurs complets dans l'éditeur, avec une version de ClientXCMS qui gère les clés réservées.
- Avec une version de ClientXCMS qui masque les mots de passe dans l'historique des courriels, la copie archivée du courriel de livraison ne contient plus celui du panel.

### Corrigé

- Un service transféré à un autre client donne son serveur au compte de ce client sur le panel. Si ce compte est créé pour l'occasion, le client reçoit ses accès par courriel.
- L'egg choisi à la commande est cherché parmi ceux du produit, puis vérifié à la livraison. Une erreur passagère du panel ne rend plus un egg indisponible jusqu'au vidage du cache.
- Le journal d'un changement d'egg liste les variables sans leur valeur.
- Une suspension n'est annoncée réussie que si le panel l'a acceptée, ou si le serveur n'existe plus. Une erreur du panel donne un échec, et la tâche planifiée recommence.
- La suspension, la réactivation et la fin d'un service agissent sur le serveur livré, même quand le client a changé l'adresse e-mail de son compte sur le panel.
- Un service dont le serveur n'existe plus sur le panel peut arriver à son terme.
- Un serveur qui a perdu son identifiant externe sur le panel est retrouvé par le numéro enregistré à la livraison ou à l'importation, si son propriétaire est bien le client. En cas de doute (autre propriétaire, autre identifiant externe, numéro inconnu), la suspension et la fin du service échouent avec la raison au lieu d'être annoncées réussies.

## [1.4.2] - 2026-12-25

### Ajouté

- Le propriétaire d'un service partage avec un sous-utilisateur, depuis l'espace client, « Se connecter au panel », « Réinstaller le serveur » et « Démarrer, arrêter et redémarrer le serveur » (ClientXCMS 2.18). Vaut aussi pour le module Wisp.

### Modifié

- Un sous-utilisateur ne voit un onglet que si le propriétaire lui en a donné la permission. Sur ClientXCMS 2.17, qui ne permet pas ce partage, un sous-utilisateur n'a plus accès aux onglets : ils restent au propriétaire et à l'équipe.
- Les boutons d'alimentation s'affichent pour un sous-utilisateur qui en a reçu la permission.

### Après la mise à jour

- Sur ClientXCMS 2.18, chaque propriétaire partage de nouveau les onglets avec ses sous-utilisateurs, depuis l'espace client : « Se connecter au panel » et « Réinstaller le serveur ».
- Mettre à jour le module Wisp (1.1.1) en même temps s'il est installé.

## [1.4.1] - 2026-12-24

### Ajouté

- Réglage par serveur : la métadonnée `accept_unencrypted_connection` à `true` accepte de joindre le panel en HTTP. Les serveurs déjà enregistrés avec un port autre que 443 et une adresse sans `http://` ni `https://`, jusque-là joints en HTTP, la reçoivent à la migration et continuent de fonctionner. Leur adresse ne change pas.
- Un panel joint en HTTP est signalé une fois par jour dans le journal, et par le test de connexion.
- L'API client annonce les champs d'un service utiles au client : le nom de l'egg et le sous-domaine choisi (ClientXCMS 2.18).

### Modifié

- Le panel est joint en HTTPS par défaut, sur le port du serveur. Une adresse saisie avec `http://` ou `https://` est utilisée telle quelle.
- Le lien du panel remis au client utilise la même adresse que les appels du module.
- Un panel qui ne répond pas en HTTPS donne, au test de connexion, un message traduit qui indique quoi vérifier.

### Corrigé

- Un renouvellement est annoncé réussi quand le panel renvoie le serveur mis à jour. Sinon, l'équipe voit la raison et peut le relancer depuis la fiche du service (ClientXCMS 2.18).
- Une réponse inattendue du panel donne un message avec son statut HTTP, aussi pour le module Wisp.

### Après la mise à jour

- Jouer les migrations juste après la mise à jour, et mettre à jour le module PteroBox en même temps s'il est installé.
- Pour chaque serveur cité dans le journal : installer un certificat sur le panel, indiquer son port HTTPS, puis retirer la métadonnée.
