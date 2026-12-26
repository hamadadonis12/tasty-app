// ignore: unused_import
import 'package:intl/intl.dart' as intl;
import 'app_localizations.dart';

// ignore_for_file: type=lint

/// The translations for French (`fr`).
class AppLocalizationsFr extends AppLocalizations {
  AppLocalizationsFr([String locale = 'fr']) : super(locale);

  @override
  String get appTitle => 'TastyLife Livreur';

  @override
  String get networkError => 'Une erreur s’est produite. Veuillez réessayer.';

  @override
  String get networkTimeout =>
      'La connexion a expiré. Vérifiez votre réseau et réessayez.';

  @override
  String get networkOffline => 'Pas de connexion. Nous continuons d’essayer.';

  @override
  String get signInNoSession =>
      'La connexion n’a pas abouti. Veuillez réessayer.';

  @override
  String get customer => 'Client';

  @override
  String get customerAddress => 'Adresse du client';

  @override
  String get vehicle => 'Véhicule';

  @override
  String get password => 'Mot de passe';

  @override
  String get hidePassword => 'Masquer le mot de passe';

  @override
  String get showPassword => 'Afficher le mot de passe';

  @override
  String get enterPassword => 'Saisissez votre mot de passe';

  @override
  String get signIn => 'Se connecter';

  @override
  String get signInTrouble =>
      'Un problème ? Contactez les opérations TastyLife.';

  @override
  String get signInIntro =>
      'Connectez-vous avec le numéro de téléphone enregistré chez TastyLife.';

  @override
  String get phoneNumber => 'Numéro de téléphone';

  @override
  String get enterPhone => 'Saisissez votre numéro de téléphone';

  @override
  String get welcome => 'Bienvenue';

  @override
  String hello(String name) {
    return 'Bonjour, $name';
  }

  @override
  String get accountOnHold => 'Compte suspendu';

  @override
  String get verificationInProgress => 'Vérification en cours';

  @override
  String get cannotGoOnline =>
      'Vous ne pouvez pas vous mettre en ligne tant que ce n’est pas réglé.';

  @override
  String get statusOffline => 'Hors ligne';

  @override
  String get statusOnlineWaiting => 'En ligne — en attente d’une commande';

  @override
  String get onlineHint =>
      'Des commandes proches vous seront proposées. Gardez l’application ouverte.';

  @override
  String get offlineHint => 'Mettez-vous en ligne pour recevoir des commandes.';

  @override
  String get goOffline => 'Se mettre hors ligne';

  @override
  String get goOnline => 'Se mettre en ligne';

  @override
  String get locationPermissionNeeded =>
      'Autorisation de localisation nécessaire';

  @override
  String get locationPermissionNeededDetail =>
      'TastyLife a besoin de votre position pour vous proposer des commandes proches.';

  @override
  String get locationBlocked => 'Autorisation de localisation bloquée';

  @override
  String get locationBlockedDetail =>
      'Ouvrez les Réglages et autorisez la localisation pour TastyLife Livreur.';

  @override
  String get locationOff => 'La localisation est désactivée';

  @override
  String get locationOffDetail =>
      'Activez la localisation pour recevoir des commandes.';

  @override
  String get locationSearching => 'Recherche de votre position';

  @override
  String get locationSearchingDetail =>
      'Nous n’avons pas pu obtenir de position. Placez-vous à un endroit plus dégagé.';

  @override
  String get locationStale => 'Position périmée';

  @override
  String get locationStaleDetail =>
      'Votre dernière position est trop ancienne pour recevoir des commandes. Actualisez pour en envoyer une nouvelle.';

  @override
  String get locationFresh => 'Position à jour';

  @override
  String get simulatedLocation => 'Position de test';

  @override
  String get refreshLocation => 'Actualiser la position';

  @override
  String get earnings => 'Gains';

  @override
  String get signOut => 'Se déconnecter';

  @override
  String get offlineBanner =>
      'Pas de connexion. Nous continuons d’essayer et tout sera mis à jour dès votre retour.';

  @override
  String get estimatedArrival => 'Arrivée estimée';

  @override
  String get order => 'Commande';

  @override
  String get noInstructions => 'Aucune instruction particulière';

  @override
  String get youEarn => 'Vous gagnez';

  @override
  String get onCompletion => 'À la livraison';

  @override
  String get currentStep => 'Étape en cours';

  @override
  String get deliverTo => 'Livrer à';

  @override
  String get area => 'Quartier';

  @override
  String get fullAddressLater =>
      'L’adresse complète apparaît une fois la commande récupérée.';

  @override
  String get address => 'Adresse';

  @override
  String get instructions => 'Instructions';

  @override
  String get enterCustomerCode => 'Saisir le code du client';

  @override
  String get verificationLocked =>
      'La vérification est bloquée après trop de codes incorrects. Contactez les opérations TastyLife pour continuer.';

  @override
  String get openRestaurantInMaps => 'Ouvrir le restaurant dans Google Maps';

  @override
  String get openCustomerInMaps => 'Ouvrir le client dans Google Maps';

  @override
  String get noMapLocation =>
      'Il n’y a pas encore d’emplacement sur la carte pour cet arrêt.';

  @override
  String get mapsCouldNotOpen =>
      'Google Maps n’a pas pu s’ouvrir sur ce téléphone.';

  @override
  String get delivery => 'Livraison';

  @override
  String get offlineDeliverySafe =>
      'Pas de connexion. Votre livraison est conservée — elle sera mise à jour dès votre retour.';

  @override
  String get pickUp => 'Retrait';

  @override
  String get restaurant => 'Restaurant';

  @override
  String get recentDeliveries => 'Livraisons récentes';

  @override
  String get noDeliveriesYet => 'Aucune livraison pour l’instant';

  @override
  String get completedDeliveriesAppear =>
      'Les livraisons terminées apparaîtront ici.';

  @override
  String get today => 'Aujourd’hui';

  @override
  String get thisWeek => 'Cette semaine';

  @override
  String get totalEarned => 'Total gagné';

  @override
  String get customerCode => 'Code du client';

  @override
  String get customerCodeIntro =>
      'Demandez au client de lire le code affiché dans son application, puis saisissez-le ici.';

  @override
  String attemptsLeft(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count tentatives restantes',
      one: '1 tentative restante',
    );
    return '$_temp0';
  }

  @override
  String get confirmDelivery => 'Confirmer la livraison';

  @override
  String get notNow => 'Pas maintenant';

  @override
  String get distanceFromRestaurant => 'Distance depuis le restaurant';

  @override
  String zones(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count zones',
      one: '1 zone',
    );
    return '$_temp0';
  }

  @override
  String get offerEstimateNote =>
      'Les distances et les temps sont des estimations. L’adresse complète apparaît une fois la commande récupérée.';

  @override
  String get items => 'Articles';

  @override
  String get reference => 'Référence';

  @override
  String get acceptOrder => 'Accepter la commande';

  @override
  String get decline => 'Refuser';

  @override
  String get newOrder => 'Nouvelle commande';

  @override
  String get kitchenNeedsAbout => 'La cuisine a besoin d’environ';

  @override
  String minutes(int count) {
    return '$count min';
  }

  @override
  String get offerExpired => 'Cette offre a expiré.';

  @override
  String get sessionEnded => 'Votre session a pris fin';

  @override
  String get signInAgain => 'Veuillez vous reconnecter pour continuer.';

  @override
  String get navigationLimitation =>
      'TastyLife garde votre livraison ouverte pendant la navigation. Votre position peut cesser d’être mise à jour pendant que vous êtes dans Google Maps — elle est renvoyée dès votre retour.';

  @override
  String get dismiss => 'Fermer';

  @override
  String secondsToRespond(int seconds) {
    return '$seconds secondes pour répondre';
  }

  @override
  String estimateOnly(String detail) {
    return 'Estimation seulement. $detail';
  }

  @override
  String get travelApproximate => 'Les temps de trajet sont des estimations.';

  @override
  String get estimatedNotRouting => 'Les temps sont des estimations.';

  @override
  String get language => 'Langue';

  @override
  String get oneDelivery => '1 livraison';

  @override
  String manyDeliveries(int count) {
    return '$count livraisons';
  }

  @override
  String deliveredEarned(String amount) {
    return 'Livrée. Vous avez gagné $amount.';
  }

  @override
  String get loadMore => 'Voir plus';

  @override
  String get updateRequiredTitle => 'Veuillez mettre à jour l’application';

  @override
  String get updateRequiredBody =>
      'Cette version de TastyLife Driver n’est plus prise en charge. Installez la dernière version depuis la boutique pour continuer à travailler.';

  @override
  String get callRestaurant => 'Appeler le restaurant';

  @override
  String get callCustomer => 'Appeler le client';

  @override
  String get callOperations => 'Appeler les opérations';

  @override
  String get askOperationsForHelp => 'Demander l’aide des opérations';

  @override
  String get helpRequested => 'Les opérations sont prévenues';

  @override
  String get handoverStuck => 'Le client ne peut pas montrer le code ?';

  @override
  String get handoverStuckLocked =>
      'Le code est bloqué après trop d’essais. Les opérations peuvent le débloquer.';

  @override
  String couldNotCall(String number) {
    return 'Ce téléphone ne peut pas appeler. Le numéro est $number.';
  }

  @override
  String get cashToCollect => 'À encaisser en espèces';

  @override
  String get applyToDrive => 'Nouveau livreur ? Postulez';

  @override
  String get fullName => 'Nom complet';

  @override
  String get enterYourName => 'Saisissez votre nom complet.';

  @override
  String get mobileNumber => 'Numéro de mobile';

  @override
  String get enterYourPhone => 'Saisissez votre numéro de mobile.';

  @override
  String get emailOptional => 'Email (facultatif)';

  @override
  String get choosePassword => 'Choisissez un mot de passe';

  @override
  String get passwordRule =>
      'Au moins 12 caractères, avec des lettres et des chiffres.';

  @override
  String get vehicleMoto => 'Moto';

  @override
  String get vehicleBicycle => 'Vélo';

  @override
  String get vehicleCar => 'Voiture';

  @override
  String get plateOptional => 'Plaque (facultatif)';

  @override
  String get vehicleModelOptional => 'Modèle du véhicule (facultatif)';

  @override
  String get sendCode => 'Recevoir un code';

  @override
  String get codeSentToPhone =>
      'Nous avons envoyé un code par SMS. Saisissez-le pour créer votre compte.';

  @override
  String get code => 'Code';

  @override
  String get createAccount => 'Créer mon compte';

  @override
  String get myDocuments => 'Mes documents';

  @override
  String get documentsIntro =>
      'Envoyez une photo nette de chaque document. TastyLife les vérifie avant que vous puissiez vous mettre en ligne.';

  @override
  String get couldNotOpenCamera =>
      'Impossible d’ouvrir l’appareil photo ou les photos.';

  @override
  String get documentIdCard => 'Carte d’identité';

  @override
  String get documentLicence => 'Permis de conduire';

  @override
  String get documentPhoto => 'Photo de vous';

  @override
  String get documentInsurance => 'Assurance (facultatif)';

  @override
  String get documentApproved => 'Approuvé';

  @override
  String get documentRejected => 'Refusé - renvoyez-le';

  @override
  String get documentWaiting => 'Envoyé - en vérification';

  @override
  String get documentNotSent => 'Pas encore envoyé';

  @override
  String get takePhoto => 'Prendre une photo';

  @override
  String get chooseFromPhotos => 'Choisir une photo';

  @override
  String deliveryCancelled(String reference) {
    return 'La livraison $reference a été annulée.';
  }

  @override
  String deliveryReassigned(String reference) {
    return 'La livraison $reference a été confiée à un autre livreur.';
  }

  @override
  String endedReason(String reason) {
    return 'Motif : $reason';
  }

  @override
  String get endedWithFood =>
      'Vous avez la commande. Gardez-la en sécurité et appelez les opérations pour savoir quoi en faire.';

  @override
  String get understood => 'Compris';

  @override
  String get thisMonth => 'Ce mois-ci';

  @override
  String get earningsLoadFailed => 'Les gains n’ont pas pu être chargés.';

  @override
  String get pullToRetry => 'Tirez vers le bas pour réessayer.';

  @override
  String get locationNeededToGoOnline =>
      'Votre position est nécessaire pour vous mettre en ligne. Activez-la, puis réessayez.';

  @override
  String get openSettings => 'Ouvrir les réglages';

  @override
  String get forgotPassword => 'Mot de passe oublié ?';

  @override
  String get forgotPasswordIntro =>
      'Saisissez le numéro avec lequel vous vous connectez. Nous vous enverrons un code par SMS.';

  @override
  String get forgotPasswordCodeSent =>
      'Si ce numéro appartient à un livreur, un code est en route. Saisissez-le et choisissez un nouveau mot de passe.';

  @override
  String get smsCode => 'Code reçu par SMS';

  @override
  String get newPassword => 'Nouveau mot de passe';

  @override
  String get setNewPassword => 'Enregistrer le mot de passe';

  @override
  String get passwordResetDone =>
      'Votre mot de passe est enregistré. Connectez-vous avec maintenant.';

  @override
  String get twoStepCodeNeeded =>
      'Saisissez le code de votre application d’authentification.';

  @override
  String get twoStepTitle => 'Connexion en deux étapes';

  @override
  String get twoStepCodeLabel => 'Code de l’application, ou code de secours';

  @override
  String get twoStepEnterCode => 'Saisissez le code';

  @override
  String get twoStepConfirm => 'Confirmer';

  @override
  String get twoStepStartAgain => 'Revenir au téléphone et au mot de passe';

  @override
  String pendingActionRefused(String message) {
    return 'Non envoyé : $message';
  }

  @override
  String get pendingTitle => 'En attente de réseau';

  @override
  String get pendingExplain =>
      'Enregistré sur ce téléphone. Envoyé automatiquement, dans cet ordre, dès qu’il y a du réseau. La livraison n’est pas mise à jour avant.';

  @override
  String get pendingSending => 'Envoi…';

  @override
  String get pendingSendNow => 'Réessayer maintenant';

  @override
  String get pendingHandover => 'Code du client';

  @override
  String get pendingHelp => 'Demande d’aide';

  @override
  String get pendingStage => 'Étape suivante';

  @override
  String get handoverCodeSaved =>
      'Pas de réseau. Le code est enregistré et sera envoyé dès qu’il y aura du réseau. La livraison n’est pas encore confirmée.';

  @override
  String get cannotDeliver => 'Je ne peux pas remettre cette commande';

  @override
  String get failedTitle => 'Que s\'est-il passé ?';

  @override
  String get failedIntro =>
      'L\'assistance TastyLife contactera le client. On vous dira quoi faire de la nourriture.';

  @override
  String get failedReasonUnreachable => 'Le client est injoignable';

  @override
  String get failedReasonWrongAddress => 'L\'adresse est fausse';

  @override
  String get failedReasonRefused => 'Le client a refusé la commande';

  @override
  String get failedReasonUnsafe => 'Il n\'est pas sûr de livrer ici';

  @override
  String get failedReasonOther => 'Autre chose';

  @override
  String failedWaitUntil(String time) {
    return 'Continuez d\'essayer de joindre le client jusqu\'à $time.';
  }

  @override
  String get failedNote => 'Ce qui s\'est passé (facultatif)';

  @override
  String get failedPhoto => 'Prenez une photo de l\'endroit où vous êtes';

  @override
  String get failedPhotoAdded => 'Photo ajoutée';

  @override
  String get failedPhotoNeeded => 'Une photo est nécessaire pour ce motif.';

  @override
  String get failedSubmit => 'Signaler et terminer';

  @override
  String documentExpires(String date) {
    return 'Expire le $date';
  }

  @override
  String get documentsRenew => 'Renouveler mes documents';

  @override
  String get documentsExpiredBanner =>
      'Un document obligatoire a expiré. Envoyez le document renouvelé pour vous remettre en ligne.';

  @override
  String get documentsExpiringBanner =>
      'Un document expire bientôt. Envoyez le document renouvelé à temps pour continuer à recevoir des commandes.';

  @override
  String get offerAlertsOff =>
      'Les notifications sont désactivées pour cette application : les nouvelles offres ne peuvent pas sonner quand elle est fermée. Activez-les pour continuer à recevoir des commandes.';

  @override
  String get offerAlertsNotFullScreen =>
      'Laissez les nouvelles offres allumer votre écran : autorisez les notifications en plein écran, pour qu’une offre s’affiche même téléphone verrouillé.';

  @override
  String get offerAlertsAllow => 'Autoriser le plein écran';

  @override
  String get waitingForSignalTitle => 'Pas de connexion';

  @override
  String get waitingForSignalBody =>
      'Vous êtes toujours connecté. Votre compte s’ouvre dès que le réseau revient.';

  @override
  String get tryAgain => 'Réessayer';

  @override
  String get earningsInPeriod => 'Sur cette période';

  @override
  String get earningsNothingInPeriod =>
      'Rien de gagné sur cette période pour l’instant';

  @override
  String get earningsNothingInPeriodBody =>
      'Chaque livraison terminée s’affiche ici avec sa rémunération.';

  @override
  String earningsFromDeliveries(String amount) {
    return 'Livraisons : $amount';
  }

  @override
  String earningsFromAdjustments(String amount) {
    return 'Ajustements : $amount';
  }

  @override
  String earningsAlsoEarned(String amount) {
    return 'Également gagné : $amount';
  }

  @override
  String earningsBaseFee(String amount) {
    return 'Forfait $amount';
  }

  @override
  String earningsDistanceFee(String amount) {
    return 'Distance $amount';
  }

  @override
  String get earningsAdjustmentsTitle => 'Ajustements';

  @override
  String get historyLoadFailed =>
      'Vos livraisons passées n’ont pas pu être chargées.';

  @override
  String earningsCashYouHold(String amount) {
    return 'Espèces que vous détenez pour TastyLife : $amount';
  }

  @override
  String get earningsCashYouHoldBody =>
      'Remettez-les au bureau. Ce que vous n’avez pas remis est déduit de vos prochains paiements, dans la limite de vos gains.';

  @override
  String get proofPhotoOptional => 'Photo de la remise (facultative)';

  @override
  String get proofPhotoRequired => 'Prendre une photo de la remise';

  @override
  String get proofPhotoTaken =>
      'Photo prise. Touchez pour en prendre une autre.';

  @override
  String get proofPhotoNeededFirst =>
      'Prenez d’abord la photo : une photo est demandée pour chaque livraison ici.';

  @override
  String get proofPhotoPrivate =>
      'Seul le support TastyLife la voit, et le client si vous laissez la commande devant la porte. Votre position en est retirée.';

  @override
  String get leaveAtDoor => 'Laisser devant la porte';

  @override
  String get leaveAtDoorHint =>
      'Le client a demandé qu’elle soit laissée devant la porte. Prenez-la en photo à cet endroit ; aucun code n’est nécessaire.';

  @override
  String get leftAtDoorDone =>
      'Laissée devant la porte. Le client peut voir votre photo.';

  @override
  String get tipFromCustomer => 'Pourboire du client (pour vous)';

  @override
  String tipInCashToCollect(String amount) {
    return 'Dont un pourboire de $amount';
  }

  @override
  String get earningsTips => 'Pourboires';

  @override
  String earningsTipEntry(String amount) {
    return '+ $amount de pourboire';
  }

  @override
  String get alsoOnThisTrip => 'Aussi dans cette course';

  @override
  String groupedOffer(String reference, int minutes) {
    return 'Une deuxième commande sur votre route : elle s’ajoute à $reference. Ce client attend environ $minutes min de plus.';
  }

  @override
  String groupedOfferPlain(String reference) {
    return 'Une deuxième commande sur votre route : elle s’ajoute à $reference.';
  }

  @override
  String get driverTermsTitle => 'Conditions des livreurs';

  @override
  String get driverTermsIntro =>
      'Lisez les conditions dans lesquelles vous travaillez. Vous devez les accepter pour vous mettre en ligne.';

  @override
  String driverTermsVersion(String version) {
    return 'Version $version';
  }

  @override
  String get acceptDriverTerms => 'J\'ai lu et j\'accepte ces conditions';

  @override
  String get driverTermsAccepted => 'Vous avez accepté ces conditions.';

  @override
  String get driverTermsNone =>
      'Il n\'y a pas encore de conditions à accepter.';

  @override
  String get driverTermsBanner =>
      'Nouvelles conditions des livreurs : lisez-les et acceptez-les pour vous mettre en ligne.';

  @override
  String get driverTermsRead => 'Lire les conditions';

  @override
  String get payoutTitle => 'Où je suis payé';

  @override
  String payoutIntro(int hours) {
    return 'Vos gains sont versés sur ce compte. Un nouveau compte est vérifié par TastyLife et utilisé au plus tôt $hours heures après le changement.';
  }

  @override
  String get payoutInUse => 'Payé sur';

  @override
  String get payoutNone =>
      'Aucun compte vérifié pour l\'instant. Ajoutez-en un pour être payé.';

  @override
  String payoutWaitingCheck(String label) {
    return '$label attend la vérification de TastyLife.';
  }

  @override
  String payoutWaitingHold(String label, String date) {
    return '$label est vérifié et sera utilisé à partir du $date.';
  }

  @override
  String payoutRejected(String label, String reason) {
    return '$label n\'a pas été accepté : $reason';
  }

  @override
  String get payoutChange => 'Changer de compte de paiement';

  @override
  String get payoutMobileMoney => 'Mobile money';

  @override
  String get payoutBank => 'Compte bancaire';

  @override
  String get payoutNetwork => 'Réseau';

  @override
  String get payoutPhone => 'Numéro mobile money';

  @override
  String get payoutBankName => 'Banque';

  @override
  String get payoutAccountNumber => 'Numéro de compte';

  @override
  String get payoutHolderName => 'Nom du titulaire du compte';

  @override
  String get payoutSave => 'Envoyer pour vérification';

  @override
  String get payoutSent =>
      'Envoyé. TastyLife va le vérifier ; d\'ici là, vous êtes payé sur votre compte actuel.';

  @override
  String get payoutFillAll => 'Remplissez tous les champs.';

  @override
  String get openMenu => 'Ouvrir le menu';

  @override
  String get mapStraightLine =>
      'La ligne sur la carte va tout droit jusqu\'à l\'arrêt ; ce n\'est pas la route. Utilisez Itinéraire pour cela.';

  @override
  String get mapNoPosition => 'Votre position n\'est pas encore connue.';

  @override
  String get mapYou => 'Vous';

  @override
  String get navigate => 'Itinéraire';

  @override
  String get call => 'Appeler';

  @override
  String get help => 'Aide';

  @override
  String get helpTitle => 'Aide pour cette livraison';

  @override
  String get openInWaze => 'Ouvrir plutôt dans Waze';

  @override
  String get wazeCouldNotOpen =>
      'Waze n\'a pas pu être ouvert sur ce téléphone.';

  @override
  String get stepGoToRestaurant => 'Aller au restaurant';

  @override
  String get stepAtRestaurant => 'Au restaurant';

  @override
  String get stepPickedUp => 'Commande récupérée';

  @override
  String get stepGoToCustomer => 'Aller chez le client';

  @override
  String get stepArrived => 'Arrivé';

  @override
  String get stepHandoverCode => 'Code de remise';

  @override
  String stepProgress(int current, int total, String name) {
    return 'Étape $current sur $total : $name';
  }

  @override
  String get swipeToConfirm => 'Glissez pour confirmer';

  @override
  String get showDetails => 'Afficher les détails';

  @override
  String get hideDetails => 'Masquer les détails';

  @override
  String offerPickupDistance(String distance) {
    return 'À $distance de vous, à vol d\'oiseau';
  }

  @override
  String get callCustomerInApp =>
      'Appeler le client dans l’application (gratuit)';

  @override
  String callCalling(String name) {
    return 'Appel vers $name…';
  }

  @override
  String callIsCalling(String name) {
    return '$name vous appelle';
  }

  @override
  String get callConnecting => 'Connexion…';

  @override
  String get callReconnecting => 'Reconnexion…';

  @override
  String get callPoorNetwork => 'Connexion faible : le son peut couper.';

  @override
  String get callNoRelay =>
      'Les appels risquent de ne pas passer sur les données mobiles pour le moment.';

  @override
  String get callPrivateNote =>
      'Appel gratuit par internet. Les numéros restent privés.';

  @override
  String get callAnswer => 'Répondre';

  @override
  String get callDecline => 'Refuser';

  @override
  String get callMute => 'Couper le micro';

  @override
  String get callUnmute => 'Activer le micro';

  @override
  String get callSpeaker => 'Haut-parleur';

  @override
  String get callHangUp => 'Raccrocher';

  @override
  String get callClose => 'Fermer';

  @override
  String get callByPhone => 'Appeler par téléphone';

  @override
  String get callTheCustomer => 'Le client';

  @override
  String get callEndedHungUp => 'Appel terminé';

  @override
  String get callEndedByOther => 'Votre correspondant a raccroché.';

  @override
  String get callEndedDeclined => 'Appel refusé';

  @override
  String get callEndedRemoteDeclined => 'Votre appel a été refusé.';

  @override
  String get callEndedNoAnswer => 'Pas de réponse.';

  @override
  String get callEndedMissed => 'Appel manqué';

  @override
  String get callEndedCancelled => 'L’appelant a raccroché.';

  @override
  String get callEndedFailed =>
      'L’appel n’a pas pu passer. Vérifiez votre réseau et réessayez.';

  @override
  String get callEndedUnavailable =>
      'Les appels ne sont pas disponibles pour le moment.';

  @override
  String get callEndedMicrophone =>
      'Autorisez le micro dans les réglages du téléphone pour passer des appels.';

  @override
  String get allowLocation => 'Autoriser la localisation';

  @override
  String appVersionLabel(String version) {
    return 'TastyLife Driver · version $version';
  }

  @override
  String get breakdownDeliveryFees => 'Frais de livraison';

  @override
  String get breakdownBonuses => 'Primes';

  @override
  String get breakdownDeductions => 'Retenues';

  @override
  String get cashToHandIn => 'Espèces à remettre';

  @override
  String get cashToHandInNotEarnings =>
      'Espèces reçues des clients pour TastyLife. Elles ne font pas partie de vos gains.';

  @override
  String get centreOnMe => 'Afficher ma position';

  @override
  String get customerNote => 'Note du client';

  @override
  String get deliveriesLabel => 'Livraisons';

  @override
  String get deliveryOne => 'Livraison';

  @override
  String documentRejectedBecause(String reason) {
    return 'Refusé : $reason. Envoyez une nouvelle photo.';
  }

  @override
  String get documentRejectedNoReason =>
      'Ce document a été refusé. Envoyez une nouvelle photo, bien nette.';

  @override
  String get documentSending => 'Envoi en cours…';

  @override
  String get documentStateMissing => 'Manquant';

  @override
  String get documentStateReview => 'En vérification';

  @override
  String get documentStateRejected => 'Refusé';

  @override
  String get documentStateExpired => 'Expiré';

  @override
  String get documentStateExpiresSoon => 'Expire bientôt';

  @override
  String get documentTipsTitle => 'Pour une photo acceptée';

  @override
  String get documentTipWhole =>
      'Tout le document dans le cadre, les quatre coins visibles';

  @override
  String get documentTipLight => 'Bonne lumière, sans reflet ni flou';

  @override
  String get documentTipReadable => 'Chaque mot et chaque chiffre se lit';

  @override
  String get documentTipFace => 'Votre visage de face, sans rien qui le cache';

  @override
  String get documentTipNoFilter =>
      'Sans filtre, sans lunettes de soleil, sans chapeau';

  @override
  String get documentsCheckProgress =>
      'Voyez ce qui est approuvé et ce qui manque encore.';

  @override
  String get documentsOpen => 'Ouvrir mes documents';

  @override
  String documentsProgress(int approved, int total) {
    return '$approved sur $total documents obligatoires approuvés';
  }

  @override
  String get earned => 'Gagné';

  @override
  String get earningsByDay => 'Gains par jour';

  @override
  String get helpAndSupport => 'Aide et assistance';

  @override
  String get helpAndSupportSubtitle => 'Appeler les opérations TastyLife';

  @override
  String get supportSheetBody =>
      'Les opérations peuvent vous aider pour votre compte, votre paie ou vos documents. Pour un problème de livraison, utilisez Aide sur l\'écran de la livraison.';

  @override
  String get howYouArePaid => 'Comment vous êtes payé';

  @override
  String get payoutScheduleNote =>
      'TastyLife verse vos gains, primes et retenues comprises, à chaque relevé, sur ce compte.';

  @override
  String get languageChoose => 'Choisissez votre langue';

  @override
  String get locationExplainerTitle => 'Autorisez votre localisation';

  @override
  String get locationExplainerBody =>
      'TastyLife a besoin de savoir où vous êtes pour vous envoyer des commandes et vous y guider.';

  @override
  String get locationReasonOrders =>
      'Recevez des commandes de restaurants proches';

  @override
  String get locationReasonCustomers =>
      'Les clients vous voient arriver avec leur commande';

  @override
  String get locationReasonPrivacy =>
      'Votre position n\'est partagée que lorsque vous êtes en ligne';

  @override
  String get lookingForOrders => 'Recherche de commandes…';

  @override
  String get youAreOffline => 'Vous êtes hors ligne';

  @override
  String get mapLocating => 'Recherche de votre position…';

  @override
  String get mapUnavailable => 'Carte indisponible';

  @override
  String get mapUnavailableBody =>
      'Les commandes arrivent toujours, et Itinéraire ouvre votre application de cartes.';

  @override
  String get seeEarnings => 'Tout voir';

  @override
  String get statusOnline => 'En ligne';

  @override
  String get statusOnDelivery => 'En livraison';

  @override
  String get statOnlineTime => 'Temps en ligne';

  @override
  String get statAcceptance => 'Acceptées';

  @override
  String get statRating => 'Note';

  @override
  String durationHoursMinutes(int hours, int minutes) {
    return '$hours h $minutes min';
  }

  @override
  String durationMinutes(int minutes) {
    return '$minutes min';
  }

  @override
  String get ratingNone => 'Pas encore de note';

  @override
  String ratingFrom(int count) {
    return '$count notes';
  }

  @override
  String offerPickupEta(String distance, int minutes) {
    return 'À $distance · environ $minutes min';
  }

  @override
  String offerDropDistance(String distance) {
    return 'Environ $distance depuis le restaurant';
  }

  @override
  String offerArriveBy(String time) {
    return 'Arrivée vers $time';
  }

  @override
  String get message => 'Message';

  @override
  String get messageCustomer => 'Envoyer un message au client';

  @override
  String get messageRestaurant => 'Envoyer un message au restaurant';

  @override
  String get quickMessagesTitle => 'Envoyer un message';

  @override
  String get quickMessagesBody =>
      'Choisissez un message. Il s’ouvre dans votre application de messages, prêt à envoyer.';

  @override
  String get quickMsgOnWayToRestaurant =>
      'Bonjour, je suis en route pour récupérer la commande.';

  @override
  String get quickMsgAtRestaurant =>
      'Bonjour, je suis au restaurant pour la commande.';

  @override
  String get quickMsgOnWayToCustomer =>
      'Bonjour, je suis en route avec votre commande.';

  @override
  String get quickMsgOutside =>
      'Bonjour, je suis devant chez vous avec votre commande.';

  @override
  String get quickMsgCannotFind =>
      'Bonjour, je ne trouve pas l’adresse. Pouvez-vous m’aider ?';

  @override
  String get writeOwnMessage => 'Écrire mon propre message';

  @override
  String couldNotMessage(String number) {
    return 'Impossible d’ouvrir les messages pour $number.';
  }

  @override
  String get remoteMaintenanceTitle => 'L’application est en maintenance';

  @override
  String remoteMaintenanceBack(String time) {
    return 'Retour prévu à $time';
  }

  @override
  String remoteSupport(String phone) {
    return 'Support : $phone';
  }

  @override
  String get remoteUpdateBody =>
      'Cette version de l’application livreur n’est plus prise en charge. Installez la dernière version depuis la boutique pour continuer à recevoir des livraisons.';

  @override
  String get remoteUpdateAvailable =>
      'Une nouvelle version de l’application livreur est disponible.';

  @override
  String get remoteUpdateNow => 'Mettre à jour';

  @override
  String get remoteUpdateLater => 'Plus tard';

  @override
  String get privacyTitle => 'Choix de confidentialité';

  @override
  String get privacyIntro =>
      'Rien n\'est activé sans votre accord. Vous pouvez changer d\'avis à tout moment.';

  @override
  String get privacyReview => 'Le texte a changé. Vérifiez à nouveau ce choix.';

  @override
  String get privacyAnalyticsTitle => 'Aider à améliorer l\'application';

  @override
  String get privacyAnalyticsBody =>
      'Partager la façon dont vous utilisez l\'application (écrans ouverts, erreurs), sans votre nom, pour que nous puissions corriger les problèmes.';

  @override
  String get privacyLocationTitle => 'Position quand vous ne travaillez pas';

  @override
  String get privacyLocationBody =>
      'Permettre à l\'application de lire votre position en arrière-plan quand vous êtes hors ligne, pour suggérer les zones animées. Pendant une livraison, votre position est toujours utilisée : cela fait partie du travail.';

  @override
  String get privacyPushTitle => 'Offres par notification';

  @override
  String get privacyPushBody =>
      'Primes, défis et nouveautés de TastyLife, en notifications.';

  @override
  String get privacySmsTitle => 'Offres par SMS';

  @override
  String get privacySmsBody => 'Primes et nouveautés par SMS à votre numéro.';

  @override
  String get chatMessage => 'Message';

  @override
  String get chatWithCustomer => 'Écrire au client';

  @override
  String chatUnreadTooltip(int count) {
    return 'Messages du client : $count non lus';
  }

  @override
  String get chatTheCustomer => 'Le client';

  @override
  String get chatTyping => 'écrit…';

  @override
  String get chatUnavailable =>
      'Les messages ne sont pas disponibles pour le moment.';

  @override
  String get chatClosed =>
      'Les messages sont possibles pendant la livraison et jusqu\'à 30 minutes après.';

  @override
  String get chatEmpty =>
      'Écrivez au client au sujet de la livraison, ou touchez un message tout prêt.';

  @override
  String get chatWrite => 'Écrire un message';

  @override
  String get chatSend => 'Envoyer';

  @override
  String get chatNotSent => 'Non envoyé. Touchez pour réessayer.';

  @override
  String get chatSending => 'Envoi…';

  @override
  String get chatRead => 'Lu';

  @override
  String get chatSent => 'Envoyé';

  @override
  String get chatMasked => 'Un numéro de téléphone ou un e-mail a été masqué.';

  @override
  String get analyticsAskTitle => 'Aider à améliorer l\'application ?';

  @override
  String get analyticsAskYes => 'Oui, partager';

  @override
  String get analyticsAskNo => 'Non merci';

  @override
  String get analyticsAskNote =>
      'Vous pouvez changer cela à tout moment dans Choix de confidentialité.';

  @override
  String get demandShow => 'Afficher les zones animées';

  @override
  String get demandHide => 'Masquer les zones animées';

  @override
  String get busyAreasTitle => 'Zones animées près de vous';

  @override
  String get busyAreasTitleCity => 'Zones animées dans votre ville';

  @override
  String get busyAreasLoading => 'Recherche des zones animées…';

  @override
  String get busyAreasNone =>
      'Aucune zone animée pour le moment. Regardez à nouveau dans quelques minutes.';

  @override
  String get busyAreasFailed =>
      'Impossible de charger les zones animées. Tirez vers le bas pour réessayer.';

  @override
  String get busyAreaVeryBusy => 'Très animée';

  @override
  String get busyAreaBusy => 'Animée';

  @override
  String get busyAreaSome => 'Quelques commandes';

  @override
  String get busyAreaNow => 'Animée en ce moment';

  @override
  String get busyAreaUsually => 'Souvent animée à cette heure';

  @override
  String busyAreaAway(String distance) {
    return 'à $distance';
  }

  @override
  String busyAreasWaiting(int count) {
    return 'Commandes en attente d’un livreur dans la ville : $count';
  }

  @override
  String get busyAreasLocationNote =>
      'Autorisez l’application à utiliser votre position pour voir les plus proches en premier. Votre position reste sur votre téléphone pour cela.';

  @override
  String get busyAreasPrivacy =>
      'D’après les lieux où les commandes sont récupérées. Rien sur les clients n’est montré.';

  @override
  String get cashHandInTitle => 'Remettez les espèces';

  @override
  String cashHeldOfLimit(String held, String limit) {
    return '$held détenus sur $limit';
  }

  @override
  String cashUsedPercent(int percent) {
    return '$percent pour cent de votre limite d’espèces utilisés';
  }

  @override
  String get cashOrdersPaused =>
      'Les commandes payées en espèces sont suspendues jusqu’à ce que vous remettiez l’argent. Les commandes payées par mobile money continuent d’arriver.';

  @override
  String get cashCloseToLimit =>
      'Vous approchez de votre limite d’espèces. Remettez l’argent bientôt pour continuer à recevoir des commandes en espèces.';

  @override
  String cashToHandInAmount(String amount) {
    return 'Remettez $amount pour repasser sous le montant d’alerte.';
  }

  @override
  String cashQuestions(String phone) {
    return 'Des questions ? Appelez le $phone';
  }

  @override
  String payoutNextStatement(String date) {
    return 'Prochain relevé : $date';
  }

  @override
  String payoutCoversWeek(String from, String to) {
    return 'Pour la semaine du $from au $to';
  }

  @override
  String payoutWithinDays(int days) {
    return 'L’argent est en général envoyé dans les $days jours qui suivent le relevé.';
  }

  @override
  String get payoutFollowsStatement =>
      'TastyLife envoie l’argent une fois le relevé établi.';

  @override
  String payoutWaiting(String amount, String number) {
    return '$amount du relevé $number est en attente de paiement.';
  }

  @override
  String get foodIsReady => 'La commande est prête';

  @override
  String offerPayWithTip(String tip, String total) {
    return '+ $tip de pourboire · $total au total';
  }

  @override
  String cashCollectFirst(String amount) {
    return 'Encaissez d’abord $amount en espèces, puis demandez le code.';
  }

  @override
  String cashCollectedConfirm(String amount) {
    return 'J’ai encaissé $amount en espèces';
  }

  @override
  String shiftOnNow(String time) {
    return 'En service jusqu\'à $time';
  }

  @override
  String shiftNext(String day, String from, String to) {
    return 'Prochain service : $day, $from – $to';
  }

  @override
  String get shiftToday => 'aujourd\'hui';

  @override
  String get shiftTomorrow => 'demain';

  @override
  String get shiftNoneBooked => 'Aucun service réservé';

  @override
  String shiftOnlyDuring(String fleet) {
    return '$fleet vous envoie des commandes uniquement pendant vos services réservés.';
  }

  @override
  String shiftMore(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count autres services cette semaine',
      one: '1 autre service cette semaine',
    );
    return '$_temp0';
  }

  @override
  String get pickupCodeTitle => 'Code de retrait';

  @override
  String get pickupCodeHint => 'Montrez-le au comptoir';

  @override
  String get chatTheRestaurant => 'Le restaurant';

  @override
  String get chatWithRestaurant => 'Écrire au restaurant';

  @override
  String get callRestaurantInApp => 'Appeler le restaurant dans l\'app';
  String get shiftRequestOpen => 'Échanger un créneau ou demander un jour de congé';

  @override
  String shiftRequestsWaiting(String count) {
    return '$count demande en attente de votre société';
  }

  @override
  String get shiftRequestTitle => 'Échanger un créneau ou demander un jour de congé';

  @override
  String shiftRequestIntro(String fleet) {
    return '$fleet répond dans les messages de l\'application.';
  }

  @override
  String get shiftRequestSwap => 'Céder un créneau';

  @override
  String get shiftRequestDayOff => 'Jour de congé';

  @override
  String get shiftRequestNoShifts => 'Aucun créneau réservé à céder.';

  @override
  String get shiftRequestAlreadyAsked => 'Déjà demandé';

  @override
  String get shiftRequestPickDay => 'Choisir le jour';

  @override
  String get shiftRequestNote => 'Pourquoi (facultatif)';

  @override
  String get shiftRequestSend => 'Envoyer à ma société';

  @override
  String get shiftRequestSending => 'Envoi…';

  @override
  String get shiftRequestSent => 'Envoyé. Votre société répondra dans vos messages.';

  @override
  String get shiftRequestYours => 'Vos demandes';

  @override
  String shiftRequestSwapLine(String date, String time) {
    return 'Céder le $date à $time';
  }

  @override
  String shiftRequestDayOffLine(String day) {
    return 'Congé le $day';
  }

  @override
  String get shiftRequestPending => 'En attente de votre société';

  @override
  String get shiftRequestApproved => 'Accepté';

  @override
  String get shiftRequestDeclined => 'Refusé';

  @override
  String get shiftRequestWithdrawn => 'Retiré';

  @override
  String get shiftRequestTakeBack => 'Retirer';

  @override
  String get inboxTitle => 'Messages';

  @override
  String get inboxEmpty => 'Pas encore de message. Les messages de votre société et les réponses à vos demandes s\'affichent ici.';

  @override
  String inboxUnread(String count) {
    return '$count nouveau(x)';
  }

  @override
  String get companyYourCompany => 'Votre société de livraison';

  @override
  String companyCall(String phone) {
    return 'Appeler le $phone';
  }

  @override
  String get companyPausedShort => 'Vous a mis en pause';

  @override
  String companyPaused(String company) {
    return '$company vous a mis en pause. Vous ne recevez plus de commandes jusqu\'à la reprise.';
  }

  @override
  String companyPausedBecause(String company, String reason) {
    return '$company vous a mis en pause : $reason. Vous ne recevez plus de commandes jusqu\'à la reprise.';
  }

  @override
  String cashLastHandIn(String amount) {
    return 'Dernière remise enregistrée : $amount';
  }
}
