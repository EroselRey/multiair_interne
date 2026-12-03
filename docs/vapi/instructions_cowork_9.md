# Consigne n° 9 à coller dans Claude Cowork (facultative, correctif 78)

Pour l'assistante VAPI « Claire Multiair France » (db2b8de8-8dfe-4356-ac23-4710f06b4093), une seule chose.
Ne touche à rien d'autre (prompt, voix, modèle, numéro, outil envoyer_demande).

**Modifier la description de l'outil `identifier_client`**

Remplace sa description par :

« Reconnaît l'appelant. À appeler au tout début de l'appel, sans argument (le numéro de l'appel suffit).
Si l'appelant n'est pas reconnu, à rappeler une seule fois avec le paramètre email dès qu'il a donné son
e-mail (épelé et confirmé) : s'il est déjà client sous un autre numéro, l'outil renvoie ce que Multiair
sait de lui. »

Vérifie que l'outil a bien deux paramètres facultatifs de type texte : `telephone` et `email` (à ajouter
s'ils manquent). Enregistre.

Pourquoi : depuis le correctif 78, la plateforme dit déjà à Claire, pour un appelant inconnu, de rappeler
l'outil avec son e-mail. L'ancienne description (« À appeler une fois, au tout début de l'appel, sans
argument ») pouvait l'en dissuader.

**Compte rendu attendu** : la nouvelle description et la liste des paramètres de l'outil.
