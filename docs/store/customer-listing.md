# TastyLife customer app: store listing drafts (RM-05)

Drafts for the App Store (App Store Connect) and Google Play (Play Console),
in English and French. Everything here describes what the app does today;
anything this repository cannot tell us is marked `[FILL IN: ...]`. Check the
character counts again after any edit: the stores refuse longer text.

The privacy answers at the end must stay in step with the privacy policy
(`docs/store/privacy-policy.md`, the same text the app shows). Change the app,
the policy and these answers together.

## Facts the owner must supply

| What | Where it is used |
|---|---|
| `[FILL IN: legal entity name]` | Seller / developer name on both stores, the privacy policy |
| `[FILL IN: registered address]` | Play Console developer address, the privacy policy |
| `[FILL IN: privacy contact email]` | The privacy policy, the Play "Data safety" contact |
| `[FILL IN: support email]` | Support contact on both stores. The app's Help screen uses `support@tastylife.cd`: confirm it is a real, watched mailbox before using it here |
| `[FILL IN: support website URL]` | App Store "Support URL" (required) |
| `[FILL IN: privacy policy URL]` | Both stores (required). Publish `docs/store/privacy-policy.md` at a public HTTPS address |
| `[FILL IN: account deletion URL]` | Google Play (required for apps with accounts): a web page that says how to delete an account without the app, for example the policy's "Your choices and rights" section with the privacy email |
| `[FILL IN: payment methods at launch]` | The descriptions below. The checkout is still changing; say only what a customer can actually use on launch day |

## App Store (App Store Connect)

| Field | Limit | English | Français |
|---|---|---|---|
| Name | 30 | TastyLife | TastyLife |
| Subtitle | 30 | Food delivery in Kinshasa (25) | Livraison de repas à Kinshasa (29) |
| Keywords | 100 | food,delivery,restaurant,Kinshasa,order,meals,takeaway,lunch,dinner,pizza,burger,DRC,Congo (90) | livraison,repas,restaurant,Kinshasa,commande,plats,déjeuner,dîner,pizza,burger,RDC,Congo,manger (95) |
| Primary category | | Food & Drink | Cuisine et boissons |
| Secondary category | | Lifestyle (optional) | Style de vie (facultatif) |
| Age rating | | Answer the questionnaire; nothing in the app calls for more than 4+ | Répondre au questionnaire ; rien dans l'app ne justifie plus que 4+ |

Add French (France) as a localisation in App Store Connect for the French
column. The description is the "Full description" below in both languages.

## Google Play (Play Console)

| Field | Limit | English | Français |
|---|---|---|---|
| App name | 30 | TastyLife: food delivery (24) | TastyLife : livraison de repas (30) |
| Short description | 80 | Order from Kinshasa restaurants and follow your delivery to your door. (70) | Commandez dans les restaurants de Kinshasa et suivez la livraison jusqu’à vous. (79) |
| Category | | Food & Drink | Cuisine et boissons |
| Tags | | Food delivery, Restaurants | Livraison de repas, Restaurants |
| Content rating | | Answer the IARC questionnaire (no violence, gambling or user-to-user chat) | Répondre au questionnaire IARC (ni violence, ni jeux d'argent, ni messagerie entre utilisateurs) |

Add French (fr-FR) as a translation in Play Console for the French column.

## Full description (both stores, 4000 characters at most)

### English

TastyLife brings the restaurants of Kinshasa to your phone. See which restaurants deliver where you are, choose your dishes and meal deals, and follow your order from the kitchen to your door.

**Look around first, sign up when you order**
Open the app and browse the menus, prices and delivery times of the restaurants that can reach you, without an account. You sign in with a code sent by SMS only when you place your first order.

**Order the way you like**
- Menus with photos, options and meal deals
- One basket per restaurant, kept even if you close the app
- Saved addresses with commune, building, floor, a landmark and a pin on the map
- The delivery fee and the total shown before you confirm
- Payment: [FILL IN: payment methods at launch]

**Follow your order**
- Every step: sent to the restaurant, being prepared, on the way, delivered
- A notification at each step; tap it to open your order
- Follow your driver on the map once your order is on its way

**And also**
- Loyalty points on your orders
- Favourite restaurants
- Voice search
- Help and support inside the app
- In French, English and Lingala
- See, download or delete your data at any time from your account

**Your privacy**
We do not sell your personal data and we do not use it for advertising. The privacy policy is in the app (Settings, Privacy policy) and at [FILL IN: privacy policy URL].

### Français

TastyLife met les restaurants de Kinshasa dans votre téléphone. Voyez quels restaurants livrent là où vous êtes, choisissez vos plats et vos menus, et suivez votre commande de la cuisine jusqu’à votre porte.

**Découvrez d’abord, inscrivez-vous en commandant**
Ouvrez l’application et parcourez les menus, les prix et les délais de livraison des restaurants qui peuvent vous livrer, sans créer de compte. Vous vous connectez avec un code reçu par SMS seulement au moment de passer votre première commande.

**Commandez comme vous voulez**
- Des menus avec photos, options et formules
- Un panier par restaurant, conservé même si vous fermez l’application
- Des adresses enregistrées avec la commune, l’immeuble, l’étage, un point de repère et un repère sur la carte
- Les frais de livraison et le total affichés avant de confirmer
- Paiement : [FILL IN: payment methods at launch]

**Suivez votre commande**
- Chaque étape : envoyée au restaurant, en préparation, en route, livrée
- Une notification à chaque étape ; touchez-la pour ouvrir votre commande
- Suivez votre livreur sur la carte dès que votre commande est en route

**Et aussi**
- Des points de fidélité sur vos commandes
- Vos restaurants favoris
- La recherche vocale
- L’aide et le support dans l’application
- En français, en anglais et en lingala
- Consultez, téléchargez ou supprimez vos données à tout moment depuis votre compte

**Votre vie privée**
Nous ne vendons pas vos données personnelles et ne les utilisons pas pour de la publicité. La politique de confidentialité est dans l’application (Paramètres, Politique de confidentialité) et à l’adresse [FILL IN: privacy policy URL].

## Privacy answers

What the app and the API keep, from `docs/ops/data-protection.md` and the
privacy policy. Not collected: audio (voice search uses the phone's own
speech recognition; the app receives only the text, which is not stored),
photos (the profile picture stays on the phone), contacts, browsing or
search history (recent searches stay on the phone), health, and any
advertising identifier. Nothing is used for tracking or advertising.

### App Store: App Privacy

"Do you or your third-party partners collect data from this app?" **Yes.**
"Is the data used to track the user?" **No** for every type.

| Data type (Type de données) | Linked to the user (Lié à l'utilisateur) | Purpose (Finalité) |
|---|---|---|
| Contact info: Name (Nom) | Yes (Oui) | App Functionality (Fonctionnalité de l'app) |
| Contact info: Email address (Adresse e-mail) | Yes | App Functionality |
| Contact info: Phone number (Numéro de téléphone) | Yes | App Functionality |
| Contact info: Physical address (Adresse postale) | Yes | App Functionality |
| Location: Precise location (Position précise) | Yes | App Functionality. Read only while the app is used; the exact point is kept with a saved address or an order |
| Location: Coarse location (Position approximative) | Yes | App Functionality. The point rounded to about 100 m while browsing |
| Financial info: Payment info (Infos de paiement) | Yes | App Functionality. Only if mobile money is offered at launch: the last four digits of the number that paid. Remove this row if not |
| Purchases: Purchase history (Historique d'achats) | Yes | App Functionality |
| User content: Customer support (Service client) | Yes | App Functionality |
| User content: Other user content (Autre contenu) | Yes | App Functionality (ratings of orders) |
| Identifiers: User ID (Identifiant utilisateur) | Yes | App Functionality |
| Identifiers: Device ID (Identifiant de l'appareil) | Yes | App Functionality (a random install id and the notification token, registered with the account) |
| Diagnostics: Crash data (Données de plantage) | No (Non) | App Functionality (Sentry and Firebase Crashlytics, no user id) |
| Diagnostics: Other diagnostic data (Autres données de diagnostic) | Yes | App Functionality (phone model, system and app versions, sent with sign-in) |

### Google Play: Data safety

| Question | Answer (Réponse) |
|---|---|
| Does your app collect or share any of the required user data types? | Yes (Oui) |
| Is all of the user data collected by your app encrypted in transit? | Yes (HTTPS) |
| Do you provide a way for users to request that their data is deleted? | Yes: in the app (Account or Settings, Delete my account) and at [FILL IN: account deletion URL] |
| Is data shared with third parties? | No. The restaurant and the driver receive what an order needs because the customer placed it, and SMS, push, maps, payment and crash-report services act on our behalf; Google does not count either as sharing |

Collected data types (Types de données collectées). "Required" means the
app cannot be used for that feature without it; none is used for
advertising or marketing.

| Category | Data type | Required or optional | Purposes |
|---|---|---|---|
| Personal info (Infos personnelles) | Name (Nom) | Required (to order) | App functionality, Account management |
| Personal info | Email address (Adresse e-mail) | Required (to order) | App functionality, Account management |
| Personal info | Phone number (Numéro de téléphone) | Required (to order) | App functionality, Account management, Fraud prevention and security (sign-in codes) |
| Personal info | Address (Adresse) | Required (to order) | App functionality |
| Personal info | User IDs (Identifiants utilisateur) | Required | Account management |
| Location (Position) | Approximate location | Optional (an address can be typed) | App functionality |
| Location | Precise location | Optional (an address can be typed) | App functionality |
| Financial info (Infos financières) | Purchase history (Historique d'achats) | Required (to order) | App functionality |
| Financial info | Other financial info | Optional; only if mobile money is offered at launch (last four digits of the paying number). Remove if not | App functionality |
| Messages | Other in-app messages (Autres messages) | Optional (help requests) | App functionality |
| App activity (Activité dans l'app) | Other user-generated content | Optional (order ratings) | App functionality |
| App info and performance | Crash logs (Journaux de plantage) | Required | Analytics (finding and fixing crashes) |
| App info and performance | Diagnostics | Required | App functionality (phone model, system and app versions) |
| Device or other IDs (Identifiants de l'appareil) | Device or other IDs | Required | App functionality (install id and notification token) |
