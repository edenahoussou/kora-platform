# Connexion sociale Passager (OAuth Facebook / TikTok / Google)

Ce runbook décrit l'activation, la vérification et le diagnostic des fournisseurs OAuth sociaux de l'API Passager. Il ne concerne que le backend, l'administration OPS et l'API ; aucun code mobile n'est décrit ici.

## Où sont stockés les identifiants

Deux sources, dans cet ordre de priorité :

1. **KORA OPS → Administration → Paramétrage → Intégrations** : les valeurs saisies ici sont chiffrées en base et ont priorité. Elles permettent de changer un secret sans redéploiement.
2. **Variables d'environnement** : utilisées en repli si l'admin n'a rien saisi.

| Provider | Variables d'environnement |
| --- | --- |
| Google | `GOOGLE_OAUTH_CLIENT_ID`, `GOOGLE_OAUTH_CLIENT_SECRET`, `GOOGLE_OAUTH_REDIRECT` |
| Facebook | `FACEBOOK_OAUTH_CLIENT_ID`, `FACEBOOK_OAUTH_CLIENT_SECRET`, `FACEBOOK_OAUTH_REDIRECT` |
| TikTok | `TIKTOK_OAUTH_CLIENT_ID`, `TIKTOK_OAUTH_CLIENT_SECRET`, `TIKTOK_OAUTH_REDIRECT` |

Les secrets ne sont jamais écrits dans Git, dans un ticket, ni dans une capture. L'interface OPS les masque après enregistrement ; seule la présence (`true` / `false`) est affichée.

## Règles d'activation

- Un fournisseur n'est actif que si **Client ID et Client secret** sont tous deux renseignés. Une saisie partielle est refusée à l'enregistrement, avec un message sur le champ manquant.
- L'URI de redirection doit être un chemin absolu (`/api/v1/auth/oauth/...`) ou une URL `https://` complète. Toute autre valeur est refusée.
- Si un appel API arrive sur un fournisseur non configuré, l'API renvoie `503` avec `error.code = provider_not_configured`. Le mobile affiche alors une indisponibilité temporaire et propose l'OTP.

## URIs de redirection à déclarer

Chez chaque fournisseur, enregistrer l'URI de l'environnement concerné :

| Environnement | Facebook | TikTok |
| --- | --- | --- |
| Staging | `https://staging.koraexpress.app/api/v1/auth/oauth/facebook/callback` | `https://staging.koraexpress.app/api/v1/auth/oauth/tiktok/callback` |
| Production | `https://api.korabus.app/api/v1/auth/oauth/facebook/callback` | `https://api.korabus.app/api/v1/auth/oauth/tiktok/callback` |
| Local | `http://kora-platform.test/api/v1/auth/oauth/facebook/callback` | `http://kora-platform.test/api/v1/auth/oauth/tiktok/callback` |

Les URI de production et de staging doivent être déclarées **en même temps** chez Meta et TikTok : un changement d'environnement ne doit pas exiger une nouvelle validation côté fournisseur.

Le flux mobile actuel n'utilise pas la redirection : le SDK natif obtient un access token, transmis à `POST /api/v1/auth/oauth/token`. Les URIs restent néanmoins nécessaires pour un éventuel flux web et pour la validation côté console fournisseur.

## Où récupérer les identifiants

- **Facebook** : Meta for Developers → votre application → Facebook Login → Paramètres. Le Client ID et le Client secret sont sur la page « Paramètres de base ».
- **TikTok** : TikTok for Developers → Manage apps → votre application → Login Kit (Client key / Client secret) et Redirect URI.

## Vérifications après activation

Configuration sans jeton, avec un code factice : la réponse doit être `422 invalid_oauth_token` (et non `503`), ce qui prouve que le fournisseur est bien configuré et que l'appel atteint Socialite.

```bash
curl -s -o /dev/null -w '%{http_code}\n' -X POST \
  'https://staging.koraexpress.app/api/v1/auth/oauth/token' \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json' \
  -d '{
    "provider": "facebook",
    "provider_token": "fake-token",
    "device_name": "Smoke Test",
    "platform": "android",
    "device_fingerprint": "0123456789abcdef0123456789abcdef"
  }'
```

Résultats attendus :

| Code | Signification |
| --- | --- |
| `422` | Fournisseur configuré, jeton refusé — comportement normal avec un faux jeton. |
| `503` | Fournisseur non configuré : vérifier Client ID / secret dans OPS. |
| `429` | Limite `auth-login` atteinte : attendre avant de relancer. |

## Diagnostic rapide

- **`503 provider_not_configured` en recette** : identifiants absents ou secret vidé lors d'un enregistrement (le champ secret est préservé si laissé vide, mais peut être effacé explicitement via « effacer le secret »).
- **`422 invalid_oauth_token` avec un vrai jeton mobile** : vérifier que l'application mobile pointe vers le même environnement (staging vs production) et que le Client ID utilisé par le SDK correspond à celui enregistré ici.
- **`422 email_required`** : le profil social n'a pas d'email (fréquent sur TikTok). Le parcours doit basculer sur l'inscription par OTP ; aucune donnée n'est créée côté API.
- **Doublon de compte suspecté** : vérifier la ligne `user_social_accounts` du couple `provider` + `provider_user_id` ; la reconnexion doit toujours retourner le même `user.uuid`.
- **Compte suspendu** : `403 account_suspended` est volontaire, la connexion sociale ne contourne pas une suspension.

## Checklist quand les secrets arrivent

1. Coller Client ID et Client secret dans OPS → Paramétrage → Intégrations pour l'environnement de recette.
2. Vérifier que les URIs de redirection ci-dessus sont bien déclarées chez Meta et TikTok.
3. Relancer la vérification `422` ci-dessus pour les deux fournisseurs.
4. Faire le test réel depuis l'application (ou avec le mobile) et consigner le résultat par fournisseur dans le ticket.
5. Ne jamais committer les secrets, ni les coller dans un ticket ou une capture.
