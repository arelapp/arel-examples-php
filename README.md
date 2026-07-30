# Arel Pro — Exemple PHP

Intégration de référence de l'[API Arel Pro](https://arelpro.com/docs) en PHP (≥ 8.1).

## Contenu

```
php/
├── .env.example
├── composer.json
├── README.md
├── create-shipping.php     # Parcours complet : compte → devis → création → PDF
├── public/
│   ├── router.php
│   └── webhook.php         # Réception + vérification HMAC des webhooks
└── src/
    └── Client.php          # Client HTTP (auth, retries, erreurs)
```

## Installation

```bash
cp .env.example .env
# Renseignez AREL_API_KEY et AREL_CLIENT_ID
# (partner.arelpro.com → Paramètres → Développeur)

composer install
```

## Créer un bordereau

```bash
php create-shipping.php
```

Ce script :

1. Appelle `GET /account` et vérifie que le compte est prêt
2. Configure l'adresse d'enlèvement si besoin (`PUT /shipping/pickup-address`)
3. Demande un devis (`POST /rates`)
4. Crée un bordereau avec une clé d'idempotence UUIDv4
5. Télécharge l'étiquette PDF via `downloadUrl` (sans reconstruire l'URL)

> **Pas de sandbox.** Un appel réussi crée un envoi réel. Annulez-le tant que le statut est `created`.

## Recevoir les webhooks

```bash
php -S localhost:4242 -t public public/router.php
# Dans un autre terminal : ngrok http 4242
```

Ajoutez `AREL_WEBHOOK_SECRET` dans `.env` (secret renvoyé par `POST /webhooks` ou `GET /webhooks`), puis abonnez votre URL publique vers `https://…/webhooks/arel`.

### Vérification de signature

```
HMAC_SHA256(secret, X-Arel-Timestamp + "." + corps_brut)
```

- Signez le **corps brut** (`php://input`), pas un JSON re-sérialisé
- Utilisez l'en-tête `X-Arel-Timestamp`, pas le champ `timestamp` du JSON
- Répondez **200 avant** de traiter (timeout Arel = 5 s)
- Dédupliquez sur `data.id` + `event`, jamais sur la signature

## Points d'attention

| Règle | Pourquoi |
| ----- | -------- |
| Accepter HTTP 200 **et** 201 sur `POST /shipping` | 200 = rejeu idempotent |
| Persister la clé d'idempotence **avant** l'appel | Survie à un crash pendant la requête |
| Ne pas utiliser un `orderId` comme clé | Collision au renvoi / 2ᵉ colis |
| Suivre `downloadUrl` verbatim | L'URL PDF contient un suffixe secret |
| Retry sur 429 et 5xx avec la **même** clé | Erreurs transitoires |
| Brancher sur `error` (slug), jamais sur `message` | Le message est de la prose non contractuelle |

## Documentation

- [Documentation API](https://arelpro.com/docs)
- URL de base : `https://api.arelpro.com/pro/api/v1`

## Licence

MIT
