// French for every phrase the customer app wraps in tr().
//
// Keys are the English text in the code. test/localization_test.dart fails
// when a tr() phrase has no entry here, so a new screen cannot ship
// half-translated.
// ignore_for_file: lines_longer_than_80_chars

const frenchStrings = <String, String>{
  'That took too long. Check your connection and try again.':
      'Cela a pris trop de temps. Vérifiez votre connexion et réessayez.',
  'No connection. Check your signal and try again.':
      'Pas de connexion. Vérifiez votre réseau et réessayez.',
  'We could not read the response. Please try again.':
      'Nous n\'avons pas pu lire la réponse. Veuillez réessayer.',
  'Something went wrong. Please try again.':
      'Une erreur s\'est produite. Veuillez réessayer.',
  'Not signed in.': 'Non connecté.',
  'Enter your mobile number, for example 089 123 4567.':
      'Entrez votre numéro de mobile, par exemple 089 123 4567.',
  'Tell us your name so the driver knows who to ask for.':
      'Dites-nous votre nom pour que le livreur sache qui demander.',
  'Enter an email address we can send receipts to.':
      'Entrez une adresse e-mail où envoyer vos reçus.',
  'Choose your location first so we know where to deliver.':
      'Choisissez d\'abord votre position pour que nous sachions où livrer.',
  'Enter a street or landmark.': 'Entrez une rue ou un point de repère.',
  'Almost there': 'Presque fini',
  'Sign in': 'Se connecter',
  'Enter your code': 'Entrez votre code',
  'Create your account': 'Créez votre compte',
  'Where should we deliver?': 'Où devons-nous livrer ?',
  'Sign in to place this order. Your cart is saved.':
      'Connectez-vous pour passer cette commande. Votre panier est conservé.',
  'We will text you a code.': 'Nous vous enverrons un code par SMS.',
  'Sent to {text}.': 'Envoyé au {text}.',
  'So we know who is ordering and where to bring it.':
      'Pour savoir qui commande et où livrer.',
  'The driver needs a street and a landmark.':
      'Le livreur a besoin d\'une rue et d\'un point de repère.',
  'Create account': 'Créer un compte',
  'Not now': 'Pas maintenant',
  'Mobile number': 'Numéro de mobile',
  'Send code': 'Envoyer le code',
  'New to TastyLife?': 'Nouveau sur TastyLife ?',
  'First name': 'Prénom',
  'Last name': 'Nom',
  'Email': 'E-mail',
  'Street or landmark': 'Rue ou point de repère',
  'Commune or neighbourhood (optional)': 'Commune ou quartier (facultatif)',
  'Building (optional)': 'Immeuble (facultatif)',
  'Floor or unit (optional)': 'Étage ou appartement (facultatif)',
  'Nearby landmark (optional)': 'Point de repère proche (facultatif)',
  'Already have an account?': 'Vous avez déjà un compte ?',
  'Save address': 'Enregistrer l\'adresse',
  'Six-digit code': 'Code à six chiffres',
  'Verify': 'Vérifier',
  'Resend in {_resendIn}s': 'Renvoyer dans {_resendIn} s',
  'Resend code': 'Renvoyer le code',
  'Simulated — no SMS was sent': 'Simulé — aucun SMS n\'a été envoyé',
  'No SMS provider is configured for this build.':
      'Aucun fournisseur SMS n\'est configuré pour cette version.',
  'Sold out until the restaurant next opens':
      'Épuisé jusqu\'à la prochaine ouverture du restaurant',
  'Not available right now': 'Indisponible pour le moment',
  'Where are we delivering?': 'Où livrons-nous ?',
  'Choose a location and we will show you who delivers there.':
      'Choisissez un lieu et nous vous montrerons qui y livre.',
  'Use my location': 'Utiliser ma position',
  'We could not load restaurants':
      'Nous n\'avons pas pu charger les restaurants',
  'Check your connection and try again.':
      'Vérifiez votre connexion et réessayez.',
  'Try again': 'Réessayer',
  // Pickup, fees and tax, items taken off (audits G-115, G-131).
  'Pick up': 'À emporter',
  'You collect it at {restaurant}. No delivery fee.':
      'Vous la retirez chez {restaurant}. Pas de frais de livraison.',
  'the restaurant': 'le restaurant',
  'Small order fee': 'Frais de petite commande',
  '{label} included': '{label} incluse',
  'Tax': 'Taxe',
  'Taken off: {quantity}× {item}': 'Retiré : {quantity}× {item}',
  'Taken off: {quantity}× {item} (refund due)':
      'Retiré : {quantity}× {item} (remboursement dû)',
  'Collected at the restaurant': 'Retirée au restaurant',
  // Ratings, help, referrals, menu details (G-111, G-129, G-127, G-125).
  'A problem with payment':
      'Un problème de paiement',
  'Add':
      'Ajouter',
  'Anything to add? (optional)':
      'Autre chose à ajouter ? (facultatif)',
  'Code added. Your friend is rewarded after your first delivered order.':
      'Code ajouté. Votre ami sera récompensé après votre première commande livrée.',
  'Code copied':
      'Code copié',
  'Contains':
      'Contient',
  'Mon':
      'Lun',
  'Tue':
      'Mar',
  'Wed':
      'Mer',
  'Thu':
      'Jeu',
  'Fri':
      'Ven',
  'Sat':
      'Sam',
  'Sun':
      'Dim',
  'How was your order?':
      'Comment était votre commande ?',
  'Invite a friend':
      'Invitez un ami',
  'Meal deals':
      'Menus combinés',
  'My order is late':
      'Ma commande est en retard',
  'Photo of {dish}':
      'Photo de {dish}',
  'Send rating':
      'Envoyer la note',
  'Sending…':
      'Envoi…',
  'Served {times}':
      'Servi {times}',
  'Something is wrong with my order':
      'Il y a un problème avec ma commande',
  'Support has your request ({reference}) and will contact you.':
      'L\'assistance a reçu votre demande ({reference}) et vous contactera.',
  'The driver (optional)':
      'Le livreur (facultatif)',
  'The restaurant':
      'Le restaurant',
  'Were you invited?':
      'Avez-vous été invité ?',
  'You get {points} points when a friend you invited receives their first order.':
      'Vous recevez {points} points quand un ami que vous avez invité reçoit sa première commande.',
  'You rated this order {score} out of 5. Thank you.':
      'Vous avez noté cette commande {score} sur 5. Merci.',
  'Your friend\'s code':
      'Le code de votre ami',
  '{count} out of 5':
      '{count} sur 5',
  '{invited} invited · {rewarded} rewarded':
      '{invited} invités · {rewarded} récompensés',
  '{points} more points to reach {tier}':
      'Encore {points} points pour atteindre {tier}',
  '{tier} member':
      'Membre {tier}',
  '1 item':
      '1 article',
  'Map showing {places}':
      'Carte montrant : {places}',
  'Last update unavailable · reconnecting':
      'Dernière mise à jour indisponible · reconnexion',
  'Last update {time} · reconnecting':
      'Dernière mise à jour {time} · reconnexion',
  'Updated just now':
      'Mis à jour à l\'instant',
  'Updated {time}':
      'Mis à jour {time}',
  'Home @address':
      'Domicile',
  'EARLIER':
      'PLUS ANCIENNES',
  'TODAY':
      'AUJOURD\'HUI',
  'ABOUT':
      'À PROPOS',
  'ACCOUNT':
      'COMPTE',
  'NOTIFICATIONS':
      'NOTIFICATIONS',
  'PREFERENCES':
      'PRÉFÉRENCES',
  'Cart, 1 item':
      'Panier, 1 article',
  'Cart, {count} items':
      'Panier, {count} articles',
  'Spicy':
      'Épicé',
  'Healthy':
      'Sain',
  'Comfort':
      'Réconfortant',
  'Cheap':
      'Petit prix',
  'Cheap eats':
      'Petits prix',
  'Date night':
      'Soirée en amoureux',
  'Café':
      'Café',
  'Cafés':
      'Cafés',
  'Italian':
      'Italien',
  'Local DRC':
      'Cuisine congolaise',
  'Asian':
      'Asiatique',
  'Late night':
      'Tard le soir',
  'Late Night':
      'Tard le soir',
  'Burgers':
      'Burgers',
  'Shawarma':
      'Shawarma',
  'Congolese':
      'Congolais',
  'Pizza':
      'Pizza',
  'Desserts':
      'Desserts',
  'Salads':
      'Salades',
  'Crêpes':
      'Crêpes',
  'Choose on the map':
      'Choisir sur la carte',
  'We are not in this area yet. Try another location, or check back soon.':
      'Nous ne sommes pas encore dans ce quartier. Essayez un autre lieu ou revenez bientôt.',
  'We need your location to show who delivers nearby. You can allow it, or choose on the map instead.':
      'Nous avons besoin de votre position pour montrer qui livre près de chez vous. Autorisez-la, ou choisissez plutôt sur la carte.',
  'Location is turned off for TastyLife. Turn it on in Settings, or choose on the map instead.':
      'La localisation est désactivée pour TastyLife. Activez-la dans les Réglages, ou choisissez plutôt sur la carte.',
  'Location services are switched off on this device. Turn them on, or choose on the map instead.':
      'Les services de localisation sont désactivés sur cet appareil. Activez-les, ou choisissez plutôt sur la carte.',
  'We could not get a fix. Try again, or choose on the map instead.':
      'Nous n\'avons pas pu vous localiser. Réessayez, ou choisissez plutôt sur la carte.',
  'We could not place you precisely enough to deliver to. Choose on the map instead.':
      'Nous n\'avons pas pu vous situer assez précisément pour livrer. Choisissez plutôt sur la carte.',
  'Use your location or one of your saved addresses instead.':
      'Utilisez plutôt votre position ou une de vos adresses enregistrées.',
  'Current location':
      'Position actuelle',
  'Using your phone’s location':
      'Selon la position de votre téléphone',
  'Test location (Gombe, Kinshasa)':
      'Position de test (Gombe, Kinshasa)',
  'Simulated for testing, not your phone’s location':
      'Simulée pour les tests, pas la position de votre téléphone',
  'Address deleted.':
      'Adresse supprimée.',
  'Address saved':
      'Adresse enregistrée',
  'Blue gate, ask for the concierge':
      'Portail bleu, demandez le concierge',
  'Default address':
      'Adresse par défaut',
  'Deliver here':
      'Livrer ici',
  'Delivery location':
      'Lieu de livraison',
  'Directions for the driver (optional)':
      'Indications pour le livreur (facultatif)',
  'Make default':
      'Définir par défaut',
  'Move the map to put the pin on your door, or use your location.':
      'Déplacez la carte pour placer le repère sur votre porte, ou utilisez votre position.',
  'Move the map to put the pin on your door.':
      'Déplacez la carte pour placer le repère sur votre porte.',
  'Pinned location':
      'Lieu choisi sur la carte',
  'Save to my addresses':
      'Enregistrer dans mes adresses',
  'Sign in at checkout to keep this address for next time.':
      'Connectez-vous au paiement pour garder cette adresse la prochaine fois.',
  'Street, building or landmark':
      'Rue, immeuble ou point de repère',
  'Street, building or landmark (optional)':
      'Rue, immeuble ou point de repère (facultatif)',
  'The pin marks where the driver will come. Move the map to adjust it.':
      'Le repère indique où viendra le livreur. Déplacez la carte pour l\'ajuster.',
  'We could not read your location. Move the map to put the pin on your door instead.':
      'Nous n\'avons pas pu lire votre position. Déplacez plutôt la carte pour placer le repère sur votre porte.',
  'default':
      'par défaut',
  'editing':
      'en modification',
  '{label} is now your default address.':
      '{label} est maintenant votre adresse par défaut.',
  '{label}, {line}, delivering here':
      '{label}, {line}, livraison ici',
  'Time shown at checkout':
      'Délai indiqué au paiement',
  'Your photo stays on this phone. It is not added to your account.':
      'Votre photo reste sur ce téléphone. Elle n\'est pas ajoutée à votre compte.',
  'Enter the code we sent': 'Saisissez le code envoyé',
  'Code': 'Code',
  'Show everyone on the map': 'Montrer tout le monde sur la carte',
  'Back': 'Retour',
  'Add to favourites': 'Ajouter aux favoris',
  'Date': 'Date',
  'Status': 'Statut',
  'Share receipt (PDF)': 'Partager le reçu (PDF)',
  'Valid until {time}': 'Valable jusqu\'à {time}',
  'Choose {group}': 'Choisissez : {group}',
  'Up to 1 option': 'Jusqu\'à 1 option',
  'Choose at least {min}': 'Choisissez-en au moins {min}',
  'The menu could not be loaded.': 'Le menu n\'a pas pu être chargé.',
  'Nobody delivers here yet': 'Personne ne livre encore ici',
  'Choose another location': 'Choisir un autre lieu',
  'We need your location to show who delivers nearby. You can allow it, or type your address instead.':
      'Nous avons besoin de votre position pour voir qui livre près de vous. Vous pouvez l\'autoriser, ou saisir votre adresse.',
  'Location is turned off for TastyLife. Turn it on in Settings, or type your address instead.':
      'La localisation est désactivée pour TastyLife. Activez-la dans Réglages, ou saisissez votre adresse.',
  'Location services are switched off on this device. Turn them on, or type your address instead.':
      'Les services de localisation sont désactivés sur cet appareil. Activez-les, ou saisissez votre adresse.',
  'We could not get a fix. Try again, or type your address instead.':
      'Nous n\'avons pas pu vous localiser. Réessayez, ou saisissez votre adresse.',
  'We could not place you precisely enough to deliver to. Type your address instead.':
      'Nous ne pouvons pas vous situer assez précisément pour livrer. Saisissez votre adresse.',
  'Choose where to deliver before checking out.':
      'Choisissez où livrer avant de commander.',
  'Your cart is empty.': 'Votre panier est vide.',
  'Save this address to your account so the driver can find you.':
      'Enregistrez cette adresse sur votre compte pour que le livreur vous trouve.',
  'Your orders': 'Vos commandes',
  'Your orders live with your account':
      'Vos commandes sont liées à votre compte',
  'Sign in to see what you have ordered before, follow a delivery and collect points.':
      'Connectez-vous pour voir vos commandes passées, suivre une livraison et cumuler des points.',
  'We could not load your orders': 'Nous n\'avons pas pu charger vos commandes',
  'No orders yet': 'Pas encore de commande',
  'When you order something, it will show up here.':
      'Quand vous commanderez, elle apparaîtra ici.',
  'On its way': 'En route',
  'Past orders': 'Commandes passées',
  'Your order': 'Votre commande',
  'Sent to the restaurant': 'Envoyée au restaurant',
  'Accepted': 'Acceptée',
  'Being prepared': 'En préparation',
  'Ready': 'Prête',
  'With a driver': 'Chez un livreur',
  'On the way': 'En chemin',
  'Delivered': 'Livrée',
  'Cancelled': 'Annulée',
  'Receipt': 'Reçu',
  'We could not load this receipt.': 'Nous n\'avons pas pu charger ce reçu.',
  'Delivered to': 'Livrée à',
  'Items': 'Articles',
  'Subtotal': 'Sous-total',
  'Delivery': 'Livraison',
  '{loyaltyPointsRedeemed} points': '{loyaltyPointsRedeemed} points',
  'Total': 'Total',
  'The delivery fee depends on how far you are from the restaurant.':
      'Les frais de livraison dépendent de votre distance au restaurant.',
  'Cancelled: {cancellationReason}': 'Annulée : {cancellationReason}',
  'Rewards': 'Récompenses',
  'Sign in to earn points': 'Connectez-vous pour gagner des points',
  'You collect points on every delivered order, and can spend them on your next one.':
      'Vous gagnez des points à chaque commande livrée, et pouvez les utiliser sur la suivante.',
  'We could not load your points': 'Nous n\'avons pas pu charger vos points',
  'Please try again.': 'Veuillez réessayer.',
  'Worth {valueCentimes} off your next order':
      'Vaut {valueCentimes} de réduction sur votre prochaine commande',
  'How you earned them': 'Comment vous les avez gagnés',
  'Points appear here once an order has been delivered.':
      'Les points apparaissent ici une fois une commande livrée.',
  'Show more': 'Voir plus',
  'Earned on a delivered order': 'Gagnés sur une commande livrée',
  'Spent on an order': 'Utilisés sur une commande',
  'Returned from a cancelled order': 'Rendus après une commande annulée',
  'Adjusted by TastyLife': 'Ajustés par TastyLife',
  'Bonus': 'Bonus',
  'Restaurant': 'Restaurant',
  'Your address': 'Votre adresse',
  'Your driver': 'Votre livreur',
  'Map with no locations to show yet':
      'Carte sans lieu à afficher pour l\'instant',
  'Map unavailable in this build. The status timeline below is live.':
      'Carte indisponible dans cette version. Le suivi ci-dessous est en direct.',
  'Map unavailable in this build': 'Carte indisponible dans cette version',
  'No Google Maps key is configured. Your order status below is live from TastyLife.':
      'Aucune clé Google Maps n\'est configurée. Le statut de votre commande ci-dessous vient en direct de TastyLife.',
  'Sign in to follow an order': 'Connectez-vous pour suivre une commande',
  'Your orders live with your account, not on this device.':
      'Vos commandes sont liées à votre compte, pas à cet appareil.',
  'Nothing on its way right now.': 'Rien en route pour le moment.',
  'Order {reference} · {status}': 'Commande {reference} · {status}',
  'Arriving around {arrivingAt}': 'Arrivée vers {arrivingAt}',
  'Call your driver': 'Appeler votre livreur',
  'Calling is unavailable in this build':
      'L\'appel n\'est pas disponible dans cette version',
  'Your handover code': 'Votre code de remise',
  'Your code appears once a driver has collected your order.':
      'Votre code apparaît quand un livreur a récupéré votre commande.',
  'Getting your code…': 'Récupération de votre code…',
  'Show my code': 'Afficher mon code',
  'Read this out to your driver. Asking again gives you a new code and stops this one working.':
      'Lisez-le à votre livreur. En demander un nouveau désactive celui-ci.',
  'Get a new code': 'Obtenir un nouveau code',
  'Points discount': 'Réduction points',
  'The restaurant is preparing your order':
      'Le restaurant prépare votre commande',
  'Ready, waiting for a driver': 'Prête, en attente d\'un livreur',
  'A driver is on the way to collect it': 'Un livreur vient la chercher',
  'On the way to you': 'En route vers vous',
  'Following your order': 'Suivi de votre commande',
  'Place order': 'Commander',
  'Sent to {name}': 'Envoyée à {name}',
  'Log out?': 'Se déconnecter ?',
  'You will need to sign in again to place orders.':
      'Vous devrez vous reconnecter pour commander.',
  'Cancel': 'Annuler',
  'Log out': 'Se déconnecter',
  'Account': 'Compte',
  'You are browsing as a guest': 'Vous naviguez en tant qu\'invité',
  'Sign in to save addresses, track orders and collect points on what you order.':
      'Connectez-vous pour enregistrer vos adresses, suivre vos commandes et cumuler des points.',
  'Browsing as a guest': 'Navigation en invité',
  'No account yet': 'Pas encore de compte',
  'Orders': 'Commandes',
  'Points': 'Points',
  'Favorites': 'Favoris',
  'Personal information': 'Informations personnelles',
  'Saved addresses': 'Adresses enregistrées',
  'Payment methods': 'Moyens de paiement',
  'Order history': 'Historique des commandes',
  'My favorites': 'Mes favoris',
  'Promotions': 'Promotions',
  'Loyalty & Rewards': 'Fidélité et récompenses',
  'Language': 'Langue',
  'Appearance': 'Apparence',
  'Notifications': 'Notifications',
  'Help & support': 'Aide et assistance',
  'Legal': 'Mentions légales',
  'Exceeds your monthly limit ({formatFc} left)':
      'Dépasse votre plafond mensuel ({formatFc} restants)',
  'Added {formatFc} via {method}': '{formatFc} ajoutés via {method}',
  'Add money': 'Ajouter de l\'argent',
  'Enter Amount': 'Saisissez le montant',
  'Monthly Remaining Limit': 'Plafond mensuel restant',
  'ADD MONEY': 'AJOUTER DE L\'ARGENT',
  'Card': 'Carte',
  'Cash on delivery': 'Paiement à la livraison',
  'Pay the driver': 'Payer le livreur',
  '{_kindLabel} added': '{_kindLabel} ajouté',
  'Add payment method': 'Ajouter un moyen de paiement',
  'Method type': 'Type de moyen',
  'Card number': 'Numéro de carte',
  'Mobile money number': 'Numéro mobile money',
  'Enter a valid card number': 'Entrez un numéro de carte valide',
  'Enter a valid number': 'Entrez un numéro valide',
  'Add method': 'Ajouter',
  'Theme': 'Thème',
  'System default': 'Par défaut du système',
  'Follow your device setting': 'Suivre le réglage de l\'appareil',
  'Light': 'Clair',
  'Always use the light theme': 'Toujours utiliser le thème clair',
  'Dark': 'Sombre',
  'Always use the dark theme': 'Toujours utiliser le thème sombre',
  'Your bag': 'Votre sac',
  'Clear': 'Vider',
  'Checkout': 'Commander',
  'Your bag is empty': 'Votre sac est vide',
  'Browse restaurants and tap a dish to add it here.':
      'Parcourez les restaurants et touchez un plat pour l\'ajouter ici.',
  'Browse restaurants': 'Voir les restaurants',
  'No restaurants matched "{categoryLabel}"':
      'Aucun restaurant ne correspond à « {categoryLabel} »',
  'Try a different category from the home screen.':
      'Essayez une autre catégorie depuis l\'accueil.',
  '{matchesLength} restaurants serve {categoryLabel} near you':
      '{matchesLength} restaurants servent {categoryLabel} près de vous',
  'Something in your order changed. Please review it and try again.':
      'Quelque chose a changé dans votre commande. Vérifiez-la et réessayez.',
  'We could not place your order. Please try again.':
      'Nous n\'avons pas pu passer votre commande. Veuillez réessayer.',
  'We could not place your order. Check your connection and tap Confirm Order to try again.':
      'Nous n\'avons pas pu passer votre commande. Vérifiez votre connexion et touchez Confirmer la commande pour réessayer.',
  'Delivery Address': 'Adresse de livraison',
  'Delivery Time': 'Heure de livraison',
  'Schedule': 'Programmer',
  'Payment Method': 'Moyen de paiement',
  'Order Summary': 'Récapitulatif',
  'Edit': 'Modifier',
  'Delivery Fee': 'Frais de livraison',
  'Confirm Order': 'Confirmer la commande',
  'Confirm Order  ·  {amount}': 'Confirmer la commande  ·  {amount}',
  'Delivery Instructions (Optional)': 'Instructions de livraison (facultatif)',
  'e.g. Ring the bell twice': 'ex. Sonnez deux fois',
  'Enter a code first.': 'Entrez d\'abord un code.',
  'Code "{code}" is not valid or has expired.':
      'Le code « {code} » est invalide ou a expiré.',
  'Offers & coupons': 'Offres et coupons',
  'Apply': 'Appliquer',
  'No "{_activeFilter}" offers right now.':
      'Aucune offre « {_activeFilter} » pour le moment.',
  '🔥 Hand-picked for you': '🔥 Choisi pour vous',
  '30% off ': '-30 %',
  'Up to 8 000 FC · on any order above 20 000 FC':
      'Jusqu\'à 8 000 FC · dès 20 000 FC de commande',
  'EXPIRES · SUN 31 MAY': 'EXPIRE · DIM. 31 MAI',
  'Use now →': 'Utiliser →',
  'Code {code} copied to clipboard': 'Code {code} copié',
  'Copy': 'Copier',
  'Select 1 option': 'Choisissez 1 option',
  'Choose up to {maxSelect}': 'Jusqu\'à {maxSelect} au choix',
  'Add as many as you like': 'Autant que vous voulez',
  'Required': 'Obligatoire',
  'Optional': 'Facultatif',
  'from {restaurantName}': 'de {restaurantName}',
  'No options to customize for this dish.':
      'Aucune option à personnaliser pour ce plat.',
  'Add to Cart  ·  {amount}': 'Ajouter au panier  ·  {amount}',
  'Keep at least one address — an order has to go somewhere.':
      'Gardez au moins une adresse — une commande doit bien aller quelque part.',
  'Enter a street or landmark first.':
      'Entrez d\'abord une rue ou un point de repère.',
  'We could not save that change. Please try again.':
      'Nous n\'avons pas pu enregistrer ce changement. Veuillez réessayer.',
  'Skip': 'Passer',
  'Set Delivery Address': 'Définir l\'adresse de livraison',
  'Move the map or search for a specific landmark.':
      'Déplacez la carte ou cherchez un point de repère précis.',
  'Search for your street or landmark':
      'Cherchez votre rue ou un point de repère',
  'Name this address': 'Nommer cette adresse',
  'Label': 'Libellé',
  'Current Location': 'Position actuelle',
  'Using GPS coordinates': 'Coordonnées GPS utilisées',
  'Save & deliver here': 'Enregistrer et livrer ici',
  'Update & deliver here': 'Mettre à jour et livrer ici',
  'Saved addresses ({savedLength})': 'Adresses enregistrées ({savedLength})',
  'Add another': 'Ajouter une autre',
  'Edit {addressLabel}': 'Modifier {addressLabel}',
  'Delete {addressLabel}': 'Supprimer {addressLabel}',
  'Keep at least one address': 'Gardez au moins une adresse',
  '· editing': '· en modification',
  'Full name': 'Nom complet',
  'Enter your name': 'Entrez votre nom',
  'Enter your email': 'Entrez votre e-mail',
  'Enter a valid email': 'Entrez un e-mail valide',
  'Phone number': 'Numéro de téléphone',
  'Enter a valid phone number': 'Entrez un numéro de téléphone valide',
  'Save changes': 'Enregistrer',
  'Explore': 'Explorer',
  'Save article': 'Enregistrer l\'article',
  'Saving articles': 'Enregistrement des articles',
  'THE ISSUE · MAY 22': 'LE NUMÉRO · 22 MAI',
  'Eat Like a Local': 'Manger comme un local',
  'A weekly editorial guide to Kinshasa\'s living kitchens — the people, dishes, and corners worth your hunger.':
      'Un guide éditorial hebdomadaire des cuisines vivantes de Kinshasa — les gens, les plats et les coins qui valent votre appétit.',
  'Chef stories this week': 'Histoires de chefs cette semaine',
  'THE FEATURE': 'LE GRAND FORMAT',
  'How Chocolate Sarayi re-invented Plateau mix shawarma':
      'Comment Chocolate Sarayi a réinventé le shawarma Plateau mix',
  'Twenty-three years behind a clay pot in Lingwala. We spent an evening following her recipe — and the diaspora who fly home for it.':
      'Vingt-trois ans derrière une marmite en terre à Lingwala. Nous avons passé une soirée à suivre sa recette — et la diaspora qui rentre pour elle.',
  'by Paul-Henri': 'par Paul-Henri',
  '6 min read': '6 min de lecture',
  'A late-night ride through Bandalungwa': 'Une virée nocturne à Bandalungwa',
  'STREET FOOD': 'CUISINE DE RUE',
  'The five plantain dishes every diaspora orders':
      'Les cinq plats de banane plantain que la diaspora commande',
  'Where Brazzaville chefs eat on their day off':
      'Où mangent les chefs de Brazzaville leur jour de repos',
  '4 min read': '4 min de lecture',
  'In {district} · {etaRange}': 'À {district} · {etaRange}',
  'Matches your {moods} mood · {etaRange}':
      'Correspond à votre humeur {moods} · {etaRange}',
  'Find My Craving': 'Trouver mon envie',
  'Not sure what to eat?': 'Vous ne savez pas quoi manger ?',
  'What\'s your mood?': 'Quelle est votre humeur ?',
  'Find my craving': 'Trouver mon envie',
  'No matches yet': 'Aucun résultat pour l\'instant',
  'Hand-picked for you': 'Choisi pour vous',
  'Try selecting different moods.': 'Essayez d\'autres humeurs.',
  '{label} copied to clipboard': '{label} copié',
  'What\'s the issue?': 'Quel est le problème ?',
  'Help & Support': 'Aide et assistance',
  'We\'re here, day & night.': 'Nous sommes là, jour et nuit.',
  'Search the help center…': 'Rechercher dans l\'aide…',
  'Contact us': 'Nous contacter',
  'Call us': 'Nous appeler',
  'Order issue?': 'Un problème de commande ?',
  'No recent orders': 'Aucune commande récente',
  'Get help': 'Obtenir de l\'aide',
  'Top FAQs': 'Questions fréquentes',
  '1 match for "{query}"': '1 résultat pour « {query} »',
  '{count} matches for "{query}"': '{count} résultats pour « {query} »',
  'No FAQ matched. Try contacting support above.':
      'Aucune question ne correspond. Essayez de contacter l\'assistance ci-dessus.',
  'Was this helpful?': 'Cette réponse vous a-t-elle aidé ?',
  'Helpful': 'Utile',
  'Thanks for the feedback!': 'Merci pour votre retour !',
  'Not helpful': 'Pas utile',
  'We\'ll improve this answer.': 'Nous allons améliorer cette réponse.',
  'How do I track my order?': 'Comment suivre ma commande ?',
  'Which mobile-money services work?':
      'Quels services mobile money sont acceptés ?',
  'Home': 'Accueil',
  'Discover': 'Découvrir',
  'Profile': 'Profil',
  'Your order is being prepared': 'Votre commande est en préparation',
  'A driver is collecting your order': 'Un livreur récupère votre commande',
  'Tap to follow your order': 'Touchez pour suivre votre commande',
  'Order Again': 'Recommander',
  'All Restaurants': 'Tous les restaurants',
  'Discover the finest culinary experiences in Kinshasa tonight.':
      'Découvrez les meilleures tables de Kinshasa ce soir.',
  'Search burgers, shawarma, crêpes…': 'Burgers, shawarma, crêpes…',
  'See All': 'Tout voir',
  '{pts} pts': '{pts} pts',
  'Removed {name} from favourites': '{name} retiré des favoris',
  'Added {name} to favourites': '{name} ajouté aux favoris',
  'Reorder': 'Recommander',
  'Tab navigation from this preview':
      'Navigation par onglets depuis cet aperçu',
  'Weekly editorial guide to Kinshasa\'s living kitchens.':
      'Guide hebdomadaire des cuisines vivantes de Kinshasa.',
  'Dining like a regular,\neverywhere in Kinshasa.':
      'Manger comme un habitué,\npartout à Kinshasa.',
  'Skip queues, unlock private chef tables, and ride with our top drivers — for the price of two dinners a month.':
      'Évitez les files, accédez aux tables de chef privées et profitez de nos meilleurs livreurs — pour le prix de deux dîners par mois.',
  'Perks': 'Avantages',
  'Priority queue': 'File prioritaire',
  'You\'re always first in line': 'Toujours le premier servi',
  'Chef\'s table': 'Table du chef',
  'Private menus and tastings': 'Menus privés et dégustations',
  'Top-rated drivers': 'Livreurs les mieux notés',
  '4.9+ rated only': 'Notés 4,9 et plus uniquement',
  '−15% every order': '−15 % sur chaque commande',
  'On every restaurant': 'Dans tous les restaurants',
  'Pop-up events': 'Événements éphémères',
  'Invite-only nights': 'Soirées sur invitation',
  '24/7 concierge': 'Conciergerie 24 h/24',
  'Direct line to ops': 'Ligne directe avec l\'équipe',
  'Try 30 days free': 'Essai gratuit de 30 jours',
  'Then 32 000 FC / month · cancel anytime':
      'Puis 32 000 FC / mois · sans engagement',
  'Subscriptions': 'Abonnements',
  'Start free trial': 'Commencer l\'essai gratuit',
  'Plan details': 'Détails de l\'offre',
  'See full plan details': 'Voir tous les détails de l\'offre',
  'Choose your language': 'Choisissez votre langue',
  'Language set to {langLabel}': 'Langue : {langLabel}',
  'Open-source licenses': 'Licences open source',
  'Terms of Service': 'Conditions d\'utilisation',
  'By using TastyLife you agree to order food and groceries through our marketplace for personal use. Orders are fulfilled by independent restaurants and delivered by independent couriers. Prices include applicable taxes; delivery and service fees are shown before you pay.':
      'En utilisant TastyLife, vous acceptez de commander repas et courses sur notre plateforme pour un usage personnel. Les commandes sont préparées par des restaurants indépendants et livrées par des coursiers indépendants. Les prix incluent les taxes applicables ; les frais de livraison et de service sont affichés avant paiement.',
  'Privacy Policy': 'Politique de confidentialité',
  'We collect your name, contact details, delivery address and order history to operate the service. Location is used only while an order is active, to match you with nearby restaurants and couriers. We do not sell your personal data. You can request export or deletion of your data from Help & Support at any time.':
      'Nous collectons votre nom, vos coordonnées, votre adresse de livraison et votre historique de commandes pour faire fonctionner le service. La localisation n\'est utilisée que pendant une commande active, pour vous associer aux restaurants et coursiers proches. Nous ne vendons pas vos données personnelles. Vous pouvez demander leur export ou leur suppression à tout moment depuis Aide et assistance.',
  'Payments & Refunds': 'Paiements et remboursements',
  'Payments are processed via Orange Money, Airtel Money, card, or cash on delivery. If an order is cancelled before the restaurant accepts it, you are refunded in full to your TastyLife wallet. Quality issues are reviewed case by case within 48 hours.':
      'Les paiements passent par Orange Money, Airtel Money, carte ou paiement à la livraison. Si une commande est annulée avant que le restaurant l\'accepte, vous êtes intégralement remboursé sur votre portefeuille TastyLife. Les problèmes de qualité sont examinés au cas par cas sous 48 heures.',
  'Courier & Restaurant Conduct': 'Conduite des coursiers et restaurants',
  'Couriers and restaurants are bound by our community standards covering hygiene, safety and respectful conduct. Report any concern through the in-app chat or Help & Support and our Kinshasa operations team will follow up.':
      'Coursiers et restaurants sont tenus par nos règles communautaires d\'hygiène, de sécurité et de respect. Signalez tout souci via le chat de l\'application ou Aide et assistance, et notre équipe à Kinshasa fera le suivi.',
  'My Favorites': 'Mes favoris',
  'Restaurants': 'Restaurants',
  'Dishes': 'Plats',
  'Remove from favourites': 'Retirer des favoris',
  'Editing favourites': 'Modification des favoris',
  'All notifications marked as read':
      'Toutes les notifications marquées comme lues',
  'Mark all read': 'Tout marquer comme lu',
  'THIS WEEK': 'CETTE SEMAINE',
  'Just now': 'À l\'instant',
  '{inMinutes} min ago': 'il y a {inMinutes} min',
  '{inHours} h ago': 'il y a {inHours} h',
  '{inDays} d ago': 'il y a {inDays} j',
  '{weeks}w ago': 'il y a {weeks} sem.',
  '{floor}mo ago': 'il y a {floor} mois',
  'Profile photo updated': 'Photo de profil mise à jour',
  'Couldn\'t open the camera. Check app permissions.':
      'Impossible d\'ouvrir l\'appareil photo. Vérifiez les autorisations.',
  'Couldn\'t open your photos. Check app permissions.':
      'Impossible d\'ouvrir vos photos. Vérifiez les autorisations.',
  'Change your photo': 'Changer votre photo',
  'Take photo': 'Prendre une photo',
  'Choose from gallery': 'Choisir dans la galerie',
  'Or pick an avatar': 'Ou choisissez un avatar',
  'Remove photo': 'Supprimer la photo',
  'Menu': 'Menu',
  'Reviews': 'Avis',
  'Info': 'Infos',
  'View bag': 'Voir le sac',
  'Categories': 'Catégories',
  'All categories': 'Toutes les catégories',
  'Address': 'Adresse',
  '{district}, Kinshasa': '{district}, Kinshasa',
  'Cuisine': 'Cuisine',
  'When do you want it?': 'Quand la voulez-vous ?',
  'Pick date & time': 'Choisir date et heure',
  'SELECT DAY': 'CHOISIR LE JOUR',
  'TIME SLOT · {toUpperCase} {2}': 'CRÉNEAU · {toUpperCase} {2}',
  'Order ASAP': 'Commander dès que possible',
  '⚡ peak': '⚡ affluence',
  'Selected': 'Sélectionné',
  'Not enough balance for this transfer': 'Solde insuffisant pour ce transfert',
  'Sent {formatFc} to {trim}': '{formatFc} envoyés à {trim}',
  'Send credit': 'Envoyer du crédit',
  'Available balance': 'Solde disponible',
  'Recipient\'s phone': 'Téléphone du destinataire',
  'Amount (FC)': 'Montant (FC)',
  'Enter an amount': 'Entrez un montant',
  'Amount exceeds your balance': 'Le montant dépasse votre solde',
  'Settings': 'Réglages',
  'Notification center': 'Centre de notifications',
  'Reset demo': 'Réinitialiser la démo',
  'Start over': 'Recommencer',
  'Legal & terms': 'Mentions et conditions',
  'App version': 'Version de l\'application',
  'TastyLife · Made in Kinshasa': 'TastyLife · Fait à Kinshasa',
  'Reset demo?': 'Réinitialiser la démo ?',
  'Clears the cart, any order in progress, order history, notifications, loyalty points and your saved preferences, then returns to the first-run state. Nothing leaves this device.':
      'Vide le panier, toute commande en cours, l\'historique, les notifications, les points de fidélité et vos préférences, puis revient à l\'état de départ. Rien ne quitte cet appareil.',
  'Reset': 'Réinitialiser',
  'Demo reset — starting again from the beginning.':
      'Démo réinitialisée — on recommence depuis le début.',
  'Voice search unavailable: {errorMsg}':
      'Recherche vocale indisponible : {errorMsg}',
  'Microphone or speech recognition is not available':
      'Le micro ou la reconnaissance vocale n\'est pas disponible',
  'Burgers, shawarma, crêpes, Burger Lab…':
      'Burgers, shawarma, crêpes, Burger Lab…',
  'Listening…': 'Écoute…',
  'Voice search': 'Recherche vocale',
  'Recent': 'Récentes',
  'Search by mood': 'Chercher par humeur',
  'No matches': 'Aucun résultat',
  'Try a different cuisine, restaurant, or dish name.':
      'Essayez une autre cuisine, un restaurant ou un plat.',
  'from {restaurantName} · {district}': 'de {restaurantName} · {district}',
  'Skip →': 'Passer →',
  'Transaction history': 'Historique des transactions',
  'No transactions yet': 'Pas encore de transaction',
  'Wallet': 'Portefeuille',
  'TASTY CREDIT': 'CRÉDIT TASTY',
  'Top Up': 'Recharger',
  'Send': 'Envoyer',
  'Add new method': 'Ajouter un moyen',
  'Recent transactions': 'Transactions récentes',
  'See all': 'Tout voir',
  'Live order tracking': 'Suivi de commande en direct',
  'Shows your order progress on the lock screen until it is delivered.':
      'Affiche l\'avancement de votre commande sur l\'écran verrouillé jusqu\'à la livraison.',
  'On time': 'À l\'heure',
  'Delayed': 'En retard',
  'Track order': 'Suivre la commande',
  'French': 'Français',
  'English': 'Anglais',
  'Lingala': 'Lingala',
  'TastyLife member': 'Membre TastyLife',
  'Good morning': 'Bonjour',
  'Good afternoon': 'Bon après-midi',
  'Good evening': 'Bonsoir',
  '{count} items · {total}': '{count} articles · {total}',
  'Promo {code} applied': 'Promo {code} appliquée',
  'No reviews yet': 'Pas encore d\'avis',
  'You are signed out.': 'Vous êtes déconnecté.',
  '1 place': '1 adresse',
  'ASAP': 'Dès que possible',
  'About {minutes} min': 'Environ {minutes} min',
  'Give support your order reference: {reference}.':
      'Donnez au support la référence de votre commande : {reference}.',
  'Place an order first to get help with it.':
      'Passez d\'abord une commande pour obtenir de l\'aide.',
  'How can we help?': 'Comment pouvons-nous vous aider ?',
  'Delivering to you': 'Livrent chez vous',
  'Pick a mood and see restaurants that match.':
      'Choisissez une humeur et voyez les restaurants qui y correspondent.',
  'Pick a few moods and we will show restaurants that match.':
      'Choisissez quelques humeurs et nous vous montrerons les restaurants qui y correspondent.',
  'Browse by cuisine': 'Parcourir par cuisine',
  'Your details are saved.': 'Vos informations sont enregistrées.',
  'Sign in to save your details.': 'Connectez-vous pour enregistrer vos informations.',
  'Saving…': 'Enregistrement…',
  'Your phone number is your sign-in. Contact support to change it.':
      'Votre numéro de téléphone sert à vous connecter. Contactez le support pour le changer.',
  'No notifications yet.\nYour order updates are on the Orders tab.':
      'Aucune notification pour l\'instant.\nLe suivi de vos commandes est dans l\'onglet Commandes.',
  'No new notifications today.': 'Aucune nouvelle notification aujourd\'hui.',
  'What is the handover code?': 'Qu\'est-ce que le code de remise ?',
  'Open Orders and tap the order on its way. Its status updates live as the restaurant and the driver move it along.':
      'Ouvrez Commandes et touchez la commande en cours. Son statut se met à jour en direct, au fil des étapes du restaurant et du livreur.',
  'Once a driver has collected your order, tracking shows "Show my code". Read the code out to the driver at your door. Asking for a new one stops the old one working.':
      'Quand un livreur a récupéré votre commande, le suivi affiche « Afficher mon code ». Lisez ce code au livreur à votre porte. En demander un nouveau désactive l\'ancien.',
  '{count} places': '{count} adresses',
  '{greeting}, {name}': '{greeting}, {name}',
  'Choose delivery location': 'Choisir le lieu de livraison',
  'System': 'Système',
  'Card view': 'Vue en cartes',
  'List view': 'Vue en liste',
  'No SMS provider is configured, so no text message is sent. The code is real and checked by the server; it is shown on screen only in local builds.':
      'Aucun fournisseur SMS n\'est configuré : aucun SMS n\'est envoyé. Le code est réel et vérifié par le serveur ; il ne s\'affiche à l\'écran que dans les versions locales.',
  'Demo payment — nothing is charged.':
      'Paiement de démonstration — rien n\'est débité.',
  // Paying at checkout: the ways to pay, points and a discount code
  // (tracker CA-14, RM-21, audit G-127).
  'Cash': 'Espèces',
  'Pay in cash when you get your order': 'Payez en espèces à la réception de votre commande',
  'Pay now from your phone': 'Payez maintenant depuis votre téléphone',
  'Use my points': 'Utiliser mes points',
  '{points} points available, worth {amount}': '{points} points disponibles, soit {amount}',
  '{points} points take {amount} off': '{points} points déduisent {amount}',
  'Discount code': 'Code de réduction',
  '{code} applied: {amount} off': '{code} appliqué : {amount} de réduction',
  'This discount code cannot be used.': 'Ce code de réduction ne peut pas être utilisé.',
  'Remove': 'Retirer',
  'Discount ({code})': 'Réduction ({code})',
  'Points ({points})': 'Points ({points})',
  'Pay {amount} with {method} to send your order to the restaurant.':
      'Payez {amount} avec {method} pour envoyer votre commande au restaurant.',
  'Your order is kept for {minutes} minutes while you pay.':
      'Votre commande est gardée {minutes} minutes le temps de payer.',
  'Mobile-money number': 'Numéro mobile money',
  'Enter the mobile-money number to pay from.': 'Saisissez le numéro mobile money qui paie.',
  'Approve the payment on your phone.': 'Validez le paiement sur votre téléphone.',
  'Pay {amount}': 'Payer {amount}',
  'The payment did not go through. Try again, or cancel the order.':
      'Le paiement n\'a pas abouti. Réessayez ou annulez la commande.',
  'No answer about the payment yet. Check your phone, then try again.':
      'Pas encore de réponse pour le paiement. Vérifiez votre téléphone, puis réessayez.',
  'Your order was cancelled. Nothing was charged.': 'Votre commande a été annulée. Rien n\'a été débité.',
  'You can always pay the driver in cash. M-Pesa, Orange Money and Airtel Money are offered at checkout when they are available; a mobile-money order goes to the restaurant once it is paid.':
      'Vous pouvez toujours payer le livreur en espèces. M-Pesa, Orange Money et Airtel Money sont proposés au paiement quand ils sont disponibles ; une commande payée par mobile money part au restaurant une fois payée.',
  'Payment selection is a demo control. No money changes hands, and no card or mobile-money account is stored.':
      'Le choix du paiement est une commande de démonstration. Aucun argent ne circule, et aucune carte ni compte mobile money n\'est enregistré.',
  'Your code comes from the server and changes each time you ask for a new one. Read it to your driver — their app never receives it.':
      'Votre code vient du serveur et change à chaque nouvelle demande. Lisez-le à votre livreur — son application ne le reçoit jamais.',
  'Status, driver and position come from TastyLife. Where there is no update yet, nothing is shown rather than estimated.':
      'Statut, livreur et position viennent de TastyLife. Sans mise à jour, rien n\'est affiché plutôt qu\'estimé.',
  'Calling is unavailable: no number-masking provider is configured, and we will not show a driver\'s personal number.':
      'Appel indisponible : aucun service de masquage de numéro n\'est configuré, et nous n\'affichons pas le numéro personnel d\'un livreur.',
  'Map unavailable in this build — no Google Maps key is configured. The order status beside it is live.':
      'Carte indisponible dans cette version — aucune clé Google Maps n\'est configurée. Le statut de la commande à côté est en direct.',
  'Android has not been built or tested for this release.':
      'Android n\'a pas été compilé ni testé pour cette version.',
  '{what} needs the backend, which is not part of this demo.':
      '{what} nécessite le serveur, qui ne fait pas partie de cette démo.',
  '{restaurantName} logo': 'Logo de {restaurantName}',
  'Cart, empty': 'Panier, vide',
  'Cart': 'Panier',
  // Cancelling before the restaurant accepts (audit CA-11).
  'Cancel order': 'Annuler la commande',
  'Cancelling…': 'Annulation…',
  'Cancel this order?': 'Annuler cette commande ?',
  'The restaurant has not started on it yet. Nothing is charged.':
      'Le restaurant ne l\'a pas encore commencée. Rien n\'est débité.',
  'Keep my order': 'Garder ma commande',
  'Could not open that here. Copy the details above instead.':
      'Impossible de l’ouvrir ici. Copiez plutôt les coordonnées ci-dessus.',
  'Up to {max} of one dish per order': 'Jusqu’à {max} du même plat par commande',
  'Your account is suspended. Please contact TastyLife support.':
      'Votre compte est suspendu. Veuillez contacter le support TastyLife.',
  'From {restaurant}': 'Chez {restaurant}',
  '{restaurant} is not delivering to you right now.': '{restaurant} ne livre pas chez vous pour le moment.',
  'This restaurant': 'Ce restaurant',
  'No restaurant near you serves this yet.': 'Aucun restaurant près de chez vous ne propose cela pour l\'instant.',
  '{restaurant} does not deliver to {place}.': '{restaurant} ne livre pas à {place}.',
  '{item} is no longer on this menu.': '{item} n\'est plus sur ce menu.',
  'An item': 'Un article',
  '{count} items': '{count} articles',
  'Your data':
      'Vos données',
  'Copy all':
      'Tout copier',
  'Close':
      'Fermer',
  'Copied. Paste it somewhere safe to keep it.':
      'Copié. Collez-le dans un endroit sûr pour le garder.',
  'Delete your account?':
      'Supprimer votre compte ?',
  'This cannot be undone. Your profile, saved addresses and points are removed. Past orders are kept for the restaurant\'s records without your name.':
      'Action définitive. Votre profil, vos adresses et vos points sont supprimés. Les commandes passées restent dans les registres du restaurant, sans votre nom.',
  'Delete my account':
      'Supprimer mon compte',
  'Your account is deleted.':
      'Votre compte est supprimé.',
  'Download my data':
      'Télécharger mes données',
  'Please update the app':
      'Veuillez mettre à jour l’application',
  'This version of TastyLife is no longer supported. Install the latest version from the store to keep ordering.':
      'Cette version de TastyLife n’est plus prise en charge. Installez la dernière version depuis la boutique pour continuer à commander.',
  'Please accept the terms and privacy policy to create an account.':
      'Veuillez accepter les conditions et la politique de confidentialité pour créer un compte.',
  'I accept the terms of use and the privacy policy':
      'J’accepte les conditions d’utilisation et la politique de confidentialité',
  'Order updates':
      'Suivi des commandes',
  'When your order is accepted, on its way and delivered':
      'Quand votre commande est acceptée, en route et livrée',
  'Offers and news':
      'Offres et nouveautés',
  'Not saved. Try again.':
      'Non enregistré. Réessayez.',
  'Work': 'Travail',
  'Other': 'Autre',
  'Sold out':
      'Épuisé',
  'Closed now':
      'Fermé pour le moment',
  'Start a new basket?':
      'Commencer un nouveau panier ?',
  'Your basket has items from {restaurant}. One order comes from one restaurant.':
      'Votre panier contient des articles de {restaurant}. Une commande vient d’un seul restaurant.',
  'another restaurant':
      'un autre restaurant',
  'Keep my basket':
      'Garder mon panier',
  'Start new basket':
      'Nouveau panier',
  'We could not read your location. Check that location is on, then try again.':
      'Impossible de lire votre position. Vérifiez que la localisation est activée, puis réessayez.',
  'Location found. Type the street or a landmark so the driver can find you.':
      'Position trouvée. Indiquez la rue ou un point de repère pour que le livreur vous trouve.',
  'Effective 2 December 2026 · Version 2026-12':
      'En vigueur le 2 décembre 2026 · Version 2026-12',
  'By using TastyLife you agree to order food through our marketplace for personal use. Orders are prepared by independent restaurants and delivered by TastyLife drivers. The price, the delivery fee and the total are shown before you confirm.':
      'En utilisant TastyLife, vous acceptez de commander des repas via notre plateforme pour un usage personnel. Les commandes sont préparées par des restaurants indépendants et livrées par des livreurs TastyLife. Le prix, les frais de livraison et le total sont affichés avant votre confirmation.',
  'We keep your name, phone number, email, saved addresses, orders and points to run the service. Your location is read when you ask the app to find you, to show the restaurants that can deliver to you and to save an address. The microphone is used only for voice search when you tap it, and the camera or photos only when you choose a profile picture; the picture stays on your phone. We do not sell your personal data. In Account you can download everything we hold about you or delete your account at any time.':
      'Nous conservons votre nom, numéro de téléphone, email, adresses enregistrées, commandes et points pour faire fonctionner le service. Votre position est lue quand vous demandez à l’application de vous localiser, pour afficher les restaurants qui livrent chez vous et enregistrer une adresse. Le micro sert uniquement à la recherche vocale quand vous l’activez, et l’appareil photo ou les photos uniquement quand vous choisissez une photo de profil ; la photo reste sur votre téléphone. Nous ne vendons pas vos données. Dans Compte, vous pouvez télécharger toutes vos données ou supprimer votre compte à tout moment.',
  'Today you pay the driver in cash when your order arrives; the driver is shown the amount to collect. Mobile money (M-Pesa, Orange Money, Airtel Money) will be offered in the app when it is available. If an order is cancelled before it reaches you, you do not pay for it. Problems with an order are reviewed by our support team.':
      'Aujourd’hui, vous payez le livreur en espèces à la livraison ; le montant à encaisser lui est indiqué. Le mobile money (M-Pesa, Orange Money, Airtel Money) sera proposé dans l’application dès qu’il sera disponible. Une commande annulée avant de vous parvenir n’est pas payée. Les problèmes de commande sont examinés par notre équipe support.',
  'Drivers and restaurants follow our standards for hygiene, safety and respectful conduct. Report any concern by phone or email from Help & Support and our Kinshasa operations team will follow up.':
      'Les livreurs et les restaurants respectent nos règles d’hygiène, de sécurité et de respect. Signalez tout problème par téléphone ou email depuis Aide et support et notre équipe à Kinshasa assurera le suivi.',
};
