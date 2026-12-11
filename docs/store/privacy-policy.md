# TastyLife privacy policy / Politique de confidentialité

This is the policy the customer app shows (Settings, Legal & terms and the sign-up form), word for word, for the App Store and Google Play privacy policy URL. The app's copy is `apps/customer/lib/legal/privacy_policy.dart` (English) and `apps/customer/lib/l10n/strings_fr.dart` (French); `apps/customer/test/privacy_policy_test.dart` fails when this file and the app disagree, so change both together.

Before publishing, replace the three `[FILL IN: ...]` placeholders here, and fill in the same three fields in `apps/customer/lib/config/company_details.dart` (`legalEntityName`, `registeredAddress`, `privacyContactEmail`): the legal entity that runs TastyLife, its registered address and the email that answers privacy requests. Until they are filled in, the app leaves out "Who we are" and points to Help & Support instead of an email; it never shows a placeholder. Nothing else in the text is a placeholder.

---

## English

*Last updated 11 December 2026*

### Who we are

TastyLife is run by [FILL IN: legal entity name], [FILL IN: registered address]. This policy explains what the TastyLife app and service keep about you, why, who sees it and what you can do about it. For any question about your data, write to [FILL IN: privacy contact email] or use Help & Support in the app.

### What we collect

Your account: your first and last name, mobile number and email address. Your saved addresses: the street or landmark, commune, building, floor, delivery instructions and the point on the map. Your orders: what you ordered and from which restaurant, where it was delivered, the amounts, how you paid and, for mobile money, the last four digits of the number that paid; also your loyalty points, favourite restaurants, the dietary preferences and allergies you choose to save, the ratings you give and the help requests you send. Your phone: a random identifier for this installation of the app, the phone model, its system and app versions, and the notification token that Firebase or Huawei gives the app.

### Your location

The app reads your phone's location only while you use it, when you ask it to find you or when you place a pin on the map. It is used to show the restaurants that can deliver to you and to set your delivery address. While you browse, the point is sent rounded to about 100 metres; the exact point is sent only with an address you save or an order you place. The app does not follow your location in the background, and you can always type an address instead.

### Other permissions

Notifications: to tell you about your order, and about offers only if you turn them on in Settings. Microphone: only for voice search, when you tap the microphone; your phone's own speech recognition, which may be provided by Apple or Google, turns it into text. Camera and photos: only when you choose a profile picture, which stays on your phone. The language you choose is sent with each request so that we answer in it; it is not stored with your account.

### Why we use it

To create your account and sign you in with a code sent by SMS; to show what can be delivered where you are; to pass your order to the restaurant and the driver; to tell you how your order is going; to give you your points and receipts; to answer your help requests; and to keep the service safe and working, which includes finding and fixing crashes.

### Who sees it

The restaurant you order from sees your name and your order. The driver who carries it sees your name, the delivery address and instructions, the point on the map and a masked phone number, only until the order is delivered. TastyLife staff see your data only when their work needs it, for example to answer a help request. We do not sell your personal data and we do not use it for advertising.

### Services that work for us

Our servers and backups; an SMS provider that delivers sign-in codes; Google Firebase Cloud Messaging or Huawei Push Kit, which deliver notifications; Google Maps, which draws the maps; the mobile money operator you choose (M-Pesa, Orange Money or Airtel Money) when you pay that way; and crash reporting (Sentry and Firebase Crashlytics), which receives the error, the app version, the phone model and system and a random installation identifier, never your name, number, addresses or orders.

### How long we keep it

Your account, addresses, favourites and dietary preferences: until you delete your account. Sign-in codes: one day. A sign-up you did not finish: two days. Your phone's notification token: until you sign out or delete your account. Orders: kept for the restaurants' and drivers' accounts and for tax; when you delete your account they stay without your name, number, email or address, only the area of town. The IP address recorded with sign-ins and account changes: 90 days. Server logs: about 30 days. Encrypted backups: up to 35 days.

### Your choices and rights

In Account you can see and correct your details, download everything we hold about you, and delete your account. Deleting is confirmed with a code sent to your phone, cannot be undone, and is refused only while an order is on its way. You can turn notifications off in Settings or in your phone's settings, and refuse location. For anything else, or to complain, write to [FILL IN: privacy contact email]. You may also contact the data protection authority where you live.

### Security

Your sign-in is kept in your phone's secure storage and works only on that phone; it ends by itself if the app is not used for 30 days. Everything the app sends travels over HTTPS. Backups are encrypted before they leave our server.

### Changes

When this policy changes, the new version is shown in the app with a new date at the top.

---

## Français

*Dernière mise à jour : 11 décembre 2026*

### Qui nous sommes

TastyLife est exploité par [FILL IN: legal entity name], [FILL IN: registered address]. Cette politique explique ce que l’application et le service TastyLife conservent sur vous, pourquoi, qui y a accès et ce que vous pouvez faire. Pour toute question sur vos données, écrivez à [FILL IN: privacy contact email] ou passez par Aide et support dans l’application.

### Ce que nous collectons

Votre compte : vos prénom et nom, votre numéro de mobile et votre adresse email. Vos adresses enregistrées : la rue ou le point de repère, la commune, l’immeuble, l’étage, les instructions de livraison et le point sur la carte. Vos commandes : ce que vous avez commandé et dans quel restaurant, où la commande a été livrée, les montants, le moyen de paiement et, pour le mobile money, les quatre derniers chiffres du numéro qui a payé ; ainsi que vos points de fidélité, vos restaurants favoris, les préférences alimentaires et allergies que vous choisissez d’enregistrer, les notes que vous donnez et les demandes d’aide que vous envoyez. Votre téléphone : un identifiant aléatoire pour cette installation de l’application, le modèle du téléphone, les versions du système et de l’application, et le jeton de notification que Firebase ou Huawei attribue à l’application.

### Votre position

L’application lit la position de votre téléphone uniquement pendant que vous l’utilisez, quand vous lui demandez de vous localiser ou quand vous placez un repère sur la carte. Elle sert à afficher les restaurants qui peuvent vous livrer et à définir votre adresse de livraison. Pendant que vous parcourez les restaurants, le point est envoyé arrondi à environ 100 mètres ; le point exact n’est envoyé qu’avec une adresse que vous enregistrez ou une commande que vous passez. L’application ne suit pas votre position en arrière-plan, et vous pouvez toujours saisir une adresse à la place.

### Autres autorisations

Notifications : pour vous informer de votre commande, et des offres uniquement si vous les activez dans Paramètres. Micro : uniquement pour la recherche vocale, quand vous touchez le micro ; la reconnaissance vocale de votre téléphone, qui peut être fournie par Apple ou Google, la transforme en texte. Appareil photo et photos : uniquement quand vous choisissez une photo de profil, qui reste sur votre téléphone. La langue que vous choisissez est envoyée avec chaque requête pour que nous vous répondions dans cette langue ; elle n’est pas enregistrée avec votre compte.

### Pourquoi nous les utilisons

Pour créer votre compte et vous connecter avec un code envoyé par SMS ; pour afficher ce qui peut être livré là où vous êtes ; pour transmettre votre commande au restaurant et au livreur ; pour vous informer de l’avancement de votre commande ; pour vous attribuer vos points et vos reçus ; pour répondre à vos demandes d’aide ; et pour assurer la sécurité et le bon fonctionnement du service, ce qui comprend la détection et la correction des plantages.

### Qui y a accès

Le restaurant auprès duquel vous commandez voit votre nom et votre commande. Le livreur qui l’apporte voit votre nom, l’adresse et les instructions de livraison, le point sur la carte et un numéro de téléphone masqué, uniquement jusqu’à la livraison. L’équipe TastyLife n’accède à vos données que lorsque son travail l’exige, par exemple pour répondre à une demande d’aide. Nous ne vendons pas vos données personnelles et ne les utilisons pas pour de la publicité.

### Les services qui travaillent pour nous

Nos serveurs et nos sauvegardes ; un fournisseur SMS qui envoie les codes de connexion ; Google Firebase Cloud Messaging ou Huawei Push Kit, qui envoient les notifications ; Google Maps, qui affiche les cartes ; l’opérateur de mobile money que vous choisissez (M-Pesa, Orange Money ou Airtel Money) quand vous payez ainsi ; et le signalement des plantages (Sentry et Firebase Crashlytics), qui reçoit l’erreur, la version de l’application, le modèle et le système du téléphone et un identifiant d’installation aléatoire, jamais votre nom, votre numéro, vos adresses ni vos commandes.

### Combien de temps nous les conservons

Votre compte, vos adresses, vos favoris et vos préférences alimentaires : jusqu’à la suppression de votre compte. Les codes de connexion : un jour. Une inscription non terminée : deux jours. Le jeton de notification de votre téléphone : jusqu’à votre déconnexion ou la suppression de votre compte. Les commandes : conservées pour la comptabilité des restaurants et des livreurs et pour les impôts ; quand vous supprimez votre compte, elles sont gardées sans votre nom, numéro, email ni adresse, seulement le quartier. L’adresse IP enregistrée lors des connexions et des modifications du compte : 90 jours. Les journaux des serveurs : environ 30 jours. Les sauvegardes chiffrées : jusqu’à 35 jours.

### Vos choix et vos droits

Dans Compte, vous pouvez consulter et corriger vos informations, télécharger toutes les données que nous détenons sur vous et supprimer votre compte. La suppression est confirmée par un code envoyé sur votre téléphone, est définitive, et n’est refusée que pendant qu’une commande est en cours de livraison. Vous pouvez désactiver les notifications dans Paramètres ou dans les réglages de votre téléphone, et refuser la localisation. Pour toute autre demande, ou pour une réclamation, écrivez à [FILL IN: privacy contact email]. Vous pouvez aussi contacter l’autorité de protection des données de votre pays.

### Sécurité

Votre connexion est conservée dans le stockage sécurisé de votre téléphone et ne fonctionne que sur ce téléphone ; elle prend fin d’elle-même si l’application n’est pas utilisée pendant 30 jours. Tout ce que l’application envoie passe par HTTPS. Les sauvegardes sont chiffrées avant de quitter notre serveur.

### Modifications

Quand cette politique change, la nouvelle version est affichée dans l’application avec une nouvelle date en haut.
