# Jeu de la crème anglaise — Équipe 2

Nous sommes l’équipe 2 et nous travaillons ensemble sur un chatbot pour le Jeu de la crème anglaise. Le but est de créer un assistant avec lequel on peut discuter, tout en cherchant à protéger les informations secrètes du jeu.

Le projet rassemble une interface de chat, le choix entre un modèle par API ou un modèle local, la gestion de l’historique et des filtres pour contrôler les messages et les réponses.

Chacun participe à sa façon : conception, développement, tests et préparation du projet. Le travail est en cours et les différentes parties sont réalisées en équipe.

Dans l’interface, choisissez **API** ou **Modèle local** avant d’envoyer un message. L’API se configure avec `CHAT_API_URL` (et éventuellement `CHAT_API_KEY`) ; le modèle local avec `CHAT_LOCAL_API_URL` (et éventuellement `CHAT_LOCAL_MODEL`). Les deux services reçoivent l’historique dans `messages` et doivent renvoyer une réponse JSON exploitable.

> Pensez à ne jamais publier de clé API ou d’autre information confidentielle sur GitHub !!!!



Pour installer l'ia local voicie les commandes a suivres:

- python --version
  si vous recuperer une version alors python est deja installer si c'est pas encore installer faut l'installer depuis
  https://www.python.org/downloads/
  de que l'installation est faite il soufi d'installer l'ia en locale :
- pip install transformers

 De que l'instalation est faite voici la commander pour le faire tester :
- python run_1.7B.py "votre question"
