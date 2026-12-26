// ignore: unused_import
import 'package:intl/intl.dart' as intl;
import 'app_localizations.dart';

// ignore_for_file: type=lint

/// The translations for English (`en`).
class AppLocalizationsEn extends AppLocalizations {
  AppLocalizationsEn([String locale = 'en']) : super(locale);

  @override
  String get appTitle => 'TastyLife Driver';

  @override
  String get networkError => 'Something went wrong. Please try again.';

  @override
  String get networkTimeout =>
      'The connection timed out. Check your signal and try again.';

  @override
  String get networkOffline => 'No connection. We will keep trying.';

  @override
  String get signInNoSession => 'Sign-in did not work. Please try again.';

  @override
  String get customer => 'Customer';

  @override
  String get customerAddress => 'Customer address';

  @override
  String get vehicle => 'Vehicle';

  @override
  String get password => 'Password';

  @override
  String get hidePassword => 'Hide password';

  @override
  String get showPassword => 'Show password';

  @override
  String get enterPassword => 'Enter your password';

  @override
  String get signIn => 'Sign in';

  @override
  String get signInTrouble => 'Having trouble? Contact TastyLife operations.';

  @override
  String get signInIntro =>
      'Sign in with the phone number registered with TastyLife.';

  @override
  String get phoneNumber => 'Phone number';

  @override
  String get enterPhone => 'Enter your phone number';

  @override
  String get welcome => 'Welcome';

  @override
  String hello(String name) {
    return 'Hello, $name';
  }

  @override
  String get accountOnHold => 'Account on hold';

  @override
  String get verificationInProgress => 'Verification in progress';

  @override
  String get cannotGoOnline => 'You cannot go online until this is resolved.';

  @override
  String get statusOffline => 'Offline';

  @override
  String get statusOnlineWaiting => 'Online — waiting for an order';

  @override
  String get onlineHint =>
      'You will be offered orders near you. Keep the app open.';

  @override
  String get offlineHint => 'Go online to start receiving orders.';

  @override
  String get goOffline => 'Go offline';

  @override
  String get goOnline => 'Go online';

  @override
  String get locationPermissionNeeded => 'Location permission needed';

  @override
  String get locationPermissionNeededDetail =>
      'TastyLife needs your location to offer you nearby orders.';

  @override
  String get locationBlocked => 'Location permission blocked';

  @override
  String get locationBlockedDetail =>
      'Open Settings and allow location for TastyLife Driver.';

  @override
  String get locationOff => 'Location is switched off';

  @override
  String get locationOffDetail =>
      'Turn on location services to receive orders.';

  @override
  String get locationSearching => 'Looking for your location';

  @override
  String get locationSearchingDetail =>
      'We could not get a position. Move somewhere with a clearer view of the sky.';

  @override
  String get locationStale => 'Location is out of date';

  @override
  String get locationStaleDetail =>
      'Your last position is too old to receive orders. Refresh to send a new one.';

  @override
  String get locationFresh => 'Location is up to date';

  @override
  String get simulatedLocation => 'Test location';

  @override
  String get refreshLocation => 'Refresh location';

  @override
  String get earnings => 'Earnings';

  @override
  String get signOut => 'Sign out';

  @override
  String get offlineBanner =>
      'No connection. We will keep trying and update everything as soon as you are back.';

  @override
  String get estimatedArrival => 'Estimated arrival';

  @override
  String get order => 'Order';

  @override
  String get noInstructions => 'No special instructions';

  @override
  String get youEarn => 'You earn';

  @override
  String get onCompletion => 'On completion';

  @override
  String get currentStep => 'Current step';

  @override
  String get deliverTo => 'Deliver to';

  @override
  String get area => 'Area';

  @override
  String get fullAddressLater =>
      'The full address appears once you have collected the order.';

  @override
  String get address => 'Address';

  @override
  String get instructions => 'Instructions';

  @override
  String get enterCustomerCode => 'Enter the customer code';

  @override
  String get verificationLocked =>
      'Verification is locked after too many incorrect codes. Contact TastyLife operations to continue.';

  @override
  String get openRestaurantInMaps => 'Open the restaurant in Google Maps';

  @override
  String get openCustomerInMaps => 'Open the customer in Google Maps';

  @override
  String get noMapLocation => 'There is no map location for this stop yet.';

  @override
  String get mapsCouldNotOpen =>
      'Google Maps could not be opened on this phone.';

  @override
  String get delivery => 'Delivery';

  @override
  String get offlineDeliverySafe =>
      'No connection. Your delivery is safe — it will update as soon as you are back.';

  @override
  String get pickUp => 'Pick up';

  @override
  String get restaurant => 'Restaurant';

  @override
  String get recentDeliveries => 'Recent deliveries';

  @override
  String get noDeliveriesYet => 'No deliveries yet';

  @override
  String get completedDeliveriesAppear =>
      'Completed deliveries will appear here.';

  @override
  String get today => 'Today';

  @override
  String get thisWeek => 'This week';

  @override
  String get totalEarned => 'Total earned';

  @override
  String get customerCode => 'Customer code';

  @override
  String get customerCodeIntro =>
      'Ask the customer to read out the code from their app, then enter it here.';

  @override
  String attemptsLeft(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count attempts left',
      one: '1 attempt left',
    );
    return '$_temp0';
  }

  @override
  String get confirmDelivery => 'Confirm delivery';

  @override
  String get notNow => 'Not now';

  @override
  String get distanceFromRestaurant => 'Distance from the restaurant';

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
      'Distances and times are estimates. The full address appears once you collect the order.';

  @override
  String get items => 'Items';

  @override
  String get reference => 'Reference';

  @override
  String get acceptOrder => 'Accept order';

  @override
  String get decline => 'Decline';

  @override
  String get newOrder => 'New order';

  @override
  String get kitchenNeedsAbout => 'Kitchen needs about';

  @override
  String minutes(int count) {
    return '$count min';
  }

  @override
  String get offerExpired => 'That offer expired.';

  @override
  String get sessionEnded => 'Your session has ended';

  @override
  String get signInAgain => 'Please sign in again to continue.';

  @override
  String get navigationLimitation =>
      'TastyLife keeps your delivery open while you navigate. Your position may stop updating while you are in Google Maps — it is sent again as soon as you come back.';

  @override
  String get dismiss => 'Dismiss';

  @override
  String secondsToRespond(int seconds) {
    return '$seconds seconds left to respond';
  }

  @override
  String estimateOnly(String detail) {
    return 'Estimate only. $detail';
  }

  @override
  String get travelApproximate => 'Travel times are estimates.';

  @override
  String get estimatedNotRouting => 'Times are estimates.';

  @override
  String get language => 'Language';

  @override
  String get oneDelivery => '1 delivery';

  @override
  String manyDeliveries(int count) {
    return '$count deliveries';
  }

  @override
  String deliveredEarned(String amount) {
    return 'Delivered. You earned $amount.';
  }

  @override
  String get loadMore => 'Load more';

  @override
  String get updateRequiredTitle => 'Please update the app';

  @override
  String get updateRequiredBody =>
      'This version of TastyLife Driver is no longer supported. Install the latest version from the store to keep working.';

  @override
  String get callRestaurant => 'Call the restaurant';

  @override
  String get callCustomer => 'Call the customer';

  @override
  String get callOperations => 'Call operations';

  @override
  String get askOperationsForHelp => 'Ask operations for help';

  @override
  String get helpRequested => 'Operations have been told';

  @override
  String get handoverStuck => 'Customer cannot show the code?';

  @override
  String get handoverStuckLocked =>
      'The code is locked after too many tries. Operations can unlock it.';

  @override
  String couldNotCall(String number) {
    return 'This phone cannot place the call. The number is $number.';
  }

  @override
  String get cashToCollect => 'Collect in cash';

  @override
  String get applyToDrive => 'New driver? Apply to drive';

  @override
  String get fullName => 'Full name';

  @override
  String get enterYourName => 'Enter your full name.';

  @override
  String get mobileNumber => 'Mobile number';

  @override
  String get enterYourPhone => 'Enter your mobile number.';

  @override
  String get emailOptional => 'Email (optional)';

  @override
  String get choosePassword => 'Choose a password';

  @override
  String get passwordRule =>
      'At least 12 characters, with letters and numbers.';

  @override
  String get vehicleMoto => 'Motorbike';

  @override
  String get vehicleBicycle => 'Bicycle';

  @override
  String get vehicleCar => 'Car';

  @override
  String get plateOptional => 'Number plate (optional)';

  @override
  String get vehicleModelOptional => 'Vehicle model (optional)';

  @override
  String get sendCode => 'Send me a code';

  @override
  String get codeSentToPhone =>
      'We sent a code to your phone by text message. Enter it to create your account.';

  @override
  String get code => 'Code';

  @override
  String get createAccount => 'Create my account';

  @override
  String get myDocuments => 'My documents';

  @override
  String get documentsIntro =>
      'Send a clear photo of each document. TastyLife checks them before you can go online.';

  @override
  String get couldNotOpenCamera => 'The camera or photos could not be opened.';

  @override
  String get documentIdCard => 'Identity card';

  @override
  String get documentLicence => 'Driving licence';

  @override
  String get documentPhoto => 'Photo of you';

  @override
  String get documentInsurance => 'Insurance (optional)';

  @override
  String get documentApproved => 'Approved';

  @override
  String get documentRejected => 'Refused - please send it again';

  @override
  String get documentWaiting => 'Sent - being checked';

  @override
  String get documentNotSent => 'Not sent yet';

  @override
  String get takePhoto => 'Take a photo';

  @override
  String get chooseFromPhotos => 'Choose from photos';

  @override
  String deliveryCancelled(String reference) {
    return 'Delivery $reference was cancelled.';
  }

  @override
  String deliveryReassigned(String reference) {
    return 'Delivery $reference was given to another driver.';
  }

  @override
  String endedReason(String reason) {
    return 'Reason: $reason';
  }

  @override
  String get endedWithFood =>
      'You have the food. Keep it safe and call operations for what to do with it.';

  @override
  String get understood => 'Understood';

  @override
  String get thisMonth => 'This month';

  @override
  String get earningsLoadFailed => 'Earnings could not be loaded.';

  @override
  String get pullToRetry => 'Pull down to try again.';

  @override
  String get locationNeededToGoOnline =>
      'Your location is needed to go online. Turn it on, then try again.';

  @override
  String get openSettings => 'Open settings';

  @override
  String get forgotPassword => 'Forgot password?';

  @override
  String get forgotPasswordIntro =>
      'Enter the phone number you sign in with. We will text you a code.';

  @override
  String get forgotPasswordCodeSent =>
      'If this number belongs to a driver, a code is on its way. Enter it and choose a new password.';

  @override
  String get smsCode => 'Code from the SMS';

  @override
  String get newPassword => 'New password';

  @override
  String get setNewPassword => 'Set new password';

  @override
  String get passwordResetDone => 'Your password is set. Sign in with it now.';

  @override
  String get twoStepCodeNeeded => 'Enter the code from your authenticator app.';

  @override
  String get twoStepTitle => 'Two-step sign-in';

  @override
  String get twoStepCodeLabel => 'Code from the app, or a recovery code';

  @override
  String get twoStepEnterCode => 'Enter the code';

  @override
  String get twoStepConfirm => 'Confirm';

  @override
  String get twoStepStartAgain => 'Back to phone and password';

  @override
  String pendingActionRefused(String message) {
    return 'Not sent: $message';
  }

  @override
  String get pendingTitle => 'Waiting for signal';

  @override
  String get pendingExplain =>
      'Saved on this phone. Sent automatically, in this order, as soon as there is signal. The delivery is not updated until then.';

  @override
  String get pendingSending => 'Sending…';

  @override
  String get pendingSendNow => 'Try now';

  @override
  String get pendingHandover => 'Customer’s code';

  @override
  String get pendingHelp => 'Request for help';

  @override
  String get pendingStage => 'Next step';

  @override
  String get handoverCodeSaved =>
      'No signal. The code is saved and will be sent as soon as there is signal. The delivery is not confirmed yet.';

  @override
  String get cannotDeliver => 'I can\'t hand this order over';

  @override
  String get failedTitle => 'What went wrong?';

  @override
  String get failedIntro =>
      'TastyLife support will contact the customer. You will be told what to do with the food.';

  @override
  String get failedReasonUnreachable => 'The customer cannot be reached';

  @override
  String get failedReasonWrongAddress => 'The address is wrong';

  @override
  String get failedReasonRefused => 'The customer refused the order';

  @override
  String get failedReasonUnsafe => 'It is not safe to deliver here';

  @override
  String get failedReasonOther => 'Something else';

  @override
  String failedWaitUntil(String time) {
    return 'Keep trying to reach the customer until $time.';
  }

  @override
  String get failedNote => 'What happened (optional)';

  @override
  String get failedPhoto => 'Take a photo of where you are';

  @override
  String get failedPhotoAdded => 'Photo added';

  @override
  String get failedPhotoNeeded => 'A photo is needed for this reason.';

  @override
  String get failedSubmit => 'Report and finish';

  @override
  String documentExpires(String date) {
    return 'Expires $date';
  }

  @override
  String get documentsRenew => 'Renew my documents';

  @override
  String get documentsExpiredBanner =>
      'A required document has expired. Send the renewed one to go online again.';

  @override
  String get documentsExpiringBanner =>
      'A document expires soon. Send the renewed one in time to keep receiving orders.';

  @override
  String get offerAlertsOff =>
      'Notifications are off for this app, so new offers cannot ring while it is closed. Turn them on to keep receiving orders.';

  @override
  String get offerAlertsNotFullScreen =>
      'Let new offers light up your screen: allow full-screen notifications, so an offer shows even when your phone is locked.';

  @override
  String get offerAlertsAllow => 'Allow full screen';

  @override
  String get waitingForSignalTitle => 'No connection';

  @override
  String get waitingForSignalBody =>
      'You are still signed in. Your account opens as soon as the signal returns.';

  @override
  String get tryAgain => 'Try again';

  @override
  String get earningsInPeriod => 'In this period';

  @override
  String get earningsNothingInPeriod => 'Nothing earned in this period yet';

  @override
  String get earningsNothingInPeriodBody =>
      'Each delivery you complete appears here with its fee.';

  @override
  String earningsFromDeliveries(String amount) {
    return 'From deliveries: $amount';
  }

  @override
  String earningsFromAdjustments(String amount) {
    return 'Adjustments: $amount';
  }

  @override
  String earningsAlsoEarned(String amount) {
    return 'Also earned: $amount';
  }

  @override
  String earningsBaseFee(String amount) {
    return 'Base fee $amount';
  }

  @override
  String earningsDistanceFee(String amount) {
    return 'Distance $amount';
  }

  @override
  String get earningsAdjustmentsTitle => 'Adjustments';

  @override
  String get historyLoadFailed => 'Your past deliveries could not be loaded.';

  @override
  String earningsCashYouHold(String amount) {
    return 'Cash you hold for TastyLife: $amount';
  }

  @override
  String get earningsCashYouHoldBody =>
      'Hand it in at the office. What you have not handed in is taken off your next payments, up to what you earn.';

  @override
  String get proofPhotoOptional => 'Photo of the hand-over (optional)';

  @override
  String get proofPhotoRequired => 'Take a photo of the hand-over';

  @override
  String get proofPhotoTaken => 'Photo taken. Tap to take another.';

  @override
  String get proofPhotoNeededFirst =>
      'Take the photo first: a photo is needed with every delivery here.';

  @override
  String get proofPhotoPrivate =>
      'Only TastyLife support sees it, and the customer if you leave the order at the door. Your location is removed from it.';

  @override
  String get leaveAtDoor => 'Leave at the door';

  @override
  String get leaveAtDoorHint =>
      'The customer asked for it to be left at the door. Take a photo of it there; no code is needed.';

  @override
  String get leftAtDoorDone =>
      'Left at the door. The customer can see your photo.';

  @override
  String get tipFromCustomer => 'Tip from the customer (yours)';

  @override
  String tipInCashToCollect(String amount) {
    return 'Includes the tip of $amount';
  }

  @override
  String get earningsTips => 'Tips';

  @override
  String earningsTipEntry(String amount) {
    return '+ $amount tip';
  }

  @override
  String get alsoOnThisTrip => 'Also on this trip';

  @override
  String groupedOffer(String reference, int minutes) {
    return 'A second order on your way: it joins $reference. That customer waits about $minutes min more.';
  }

  @override
  String groupedOfferPlain(String reference) {
    return 'A second order on your way: it joins $reference.';
  }

  @override
  String get driverTermsTitle => 'Driver terms';

  @override
  String get driverTermsIntro =>
      'Read the terms you work under. You need to accept them to go online.';

  @override
  String driverTermsVersion(String version) {
    return 'Version $version';
  }

  @override
  String get acceptDriverTerms => 'I have read and accept these terms';

  @override
  String get driverTermsAccepted => 'You have accepted these terms.';

  @override
  String get driverTermsNone => 'There are no terms to accept yet.';

  @override
  String get driverTermsBanner =>
      'New driver terms: read and accept them to go online.';

  @override
  String get driverTermsRead => 'Read the terms';

  @override
  String get payoutTitle => 'Where I am paid';

  @override
  String payoutIntro(int hours) {
    return 'Your earnings are paid to this account. A new one is checked by TastyLife and used $hours hours after the change at the earliest.';
  }

  @override
  String get payoutInUse => 'Paid to';

  @override
  String get payoutNone =>
      'No account checked yet. Add one so you can be paid.';

  @override
  String payoutWaitingCheck(String label) {
    return '$label is waiting for TastyLife to check it.';
  }

  @override
  String payoutWaitingHold(String label, String date) {
    return '$label is checked and will be used from $date.';
  }

  @override
  String payoutRejected(String label, String reason) {
    return '$label was not accepted: $reason';
  }

  @override
  String get payoutChange => 'Change payout account';

  @override
  String get payoutMobileMoney => 'Mobile money';

  @override
  String get payoutBank => 'Bank account';

  @override
  String get payoutNetwork => 'Network';

  @override
  String get payoutPhone => 'Mobile money number';

  @override
  String get payoutBankName => 'Bank';

  @override
  String get payoutAccountNumber => 'Account number';

  @override
  String get payoutHolderName => 'Name on the account';

  @override
  String get payoutSave => 'Send for checking';

  @override
  String get payoutSent =>
      'Sent. TastyLife will check it; until then you are paid to your current account.';

  @override
  String get payoutFillAll => 'Fill in every field.';

  @override
  String get openMenu => 'Open the menu';

  @override
  String get mapStraightLine =>
      'The line on the map goes straight to the stop; it is not the road route. Use Navigate for that.';

  @override
  String get mapNoPosition => 'Your position is not known yet.';

  @override
  String get mapYou => 'You';

  @override
  String get navigate => 'Navigate';

  @override
  String get call => 'Call';

  @override
  String get help => 'Help';

  @override
  String get helpTitle => 'Help with this delivery';

  @override
  String get openInWaze => 'Open in Waze instead';

  @override
  String get wazeCouldNotOpen => 'Waze could not be opened on this phone.';

  @override
  String get stepGoToRestaurant => 'Go to the restaurant';

  @override
  String get stepAtRestaurant => 'At the restaurant';

  @override
  String get stepPickedUp => 'Picked up';

  @override
  String get stepGoToCustomer => 'Go to the customer';

  @override
  String get stepArrived => 'Arrived';

  @override
  String get stepHandoverCode => 'Handover code';

  @override
  String stepProgress(int current, int total, String name) {
    return 'Step $current of $total: $name';
  }

  @override
  String get swipeToConfirm => 'Swipe to confirm';

  @override
  String get showDetails => 'Show details';

  @override
  String get hideDetails => 'Hide details';

  @override
  String offerPickupDistance(String distance) {
    return '$distance from you, in a straight line';
  }

  @override
  String get callCustomerInApp => 'Call the customer in the app (free)';

  @override
  String callCalling(String name) {
    return 'Calling $name…';
  }

  @override
  String callIsCalling(String name) {
    return '$name is calling';
  }

  @override
  String get callConnecting => 'Connecting…';

  @override
  String get callReconnecting => 'Reconnecting…';

  @override
  String get callPoorNetwork => 'Poor connection: the sound may cut out.';

  @override
  String get callNoRelay => 'Calls may not connect on mobile data right now.';

  @override
  String get callPrivateNote =>
      'Free call over the internet. Phone numbers stay private.';

  @override
  String get callAnswer => 'Answer';

  @override
  String get callDecline => 'Decline';

  @override
  String get callMute => 'Mute';

  @override
  String get callUnmute => 'Unmute';

  @override
  String get callSpeaker => 'Speaker';

  @override
  String get callHangUp => 'End';

  @override
  String get callClose => 'Close';

  @override
  String get callByPhone => 'Call by phone instead';

  @override
  String get callTheCustomer => 'The customer';

  @override
  String get callEndedHungUp => 'Call ended';

  @override
  String get callEndedByOther => 'The other person hung up.';

  @override
  String get callEndedDeclined => 'Call declined';

  @override
  String get callEndedRemoteDeclined => 'Your call was declined.';

  @override
  String get callEndedNoAnswer => 'No answer.';

  @override
  String get callEndedMissed => 'Missed call';

  @override
  String get callEndedCancelled => 'The caller hung up.';

  @override
  String get callEndedFailed =>
      'The call could not connect. Check your signal and try again.';

  @override
  String get callEndedUnavailable => 'Calls are not available right now.';

  @override
  String get callEndedMicrophone =>
      'Allow the microphone in your phone settings to make calls.';

  @override
  String get allowLocation => 'Allow location';

  @override
  String appVersionLabel(String version) {
    return 'TastyLife Driver · version $version';
  }

  @override
  String get breakdownDeliveryFees => 'Delivery fees';

  @override
  String get breakdownBonuses => 'Bonuses';

  @override
  String get breakdownDeductions => 'Deductions';

  @override
  String get cashToHandIn => 'Cash to hand in';

  @override
  String get cashToHandInNotEarnings =>
      'Cash you took from customers for TastyLife. It is not part of your earnings.';

  @override
  String get centreOnMe => 'Show my position';

  @override
  String get customerNote => 'Customer\'s note';

  @override
  String get deliveriesLabel => 'Deliveries';

  @override
  String get deliveryOne => 'Delivery';

  @override
  String documentRejectedBecause(String reason) {
    return 'Refused: $reason. Send a new photo.';
  }

  @override
  String get documentRejectedNoReason =>
      'This document was refused. Send a new, clear photo.';

  @override
  String get documentSending => 'Sending…';

  @override
  String get documentStateMissing => 'Missing';

  @override
  String get documentStateReview => 'Under review';

  @override
  String get documentStateRejected => 'Refused';

  @override
  String get documentStateExpired => 'Expired';

  @override
  String get documentStateExpiresSoon => 'Expires soon';

  @override
  String get documentTipsTitle => 'For a photo that is accepted';

  @override
  String get documentTipWhole =>
      'The whole document in the frame, all four corners';

  @override
  String get documentTipLight => 'Good light, no glare and no blur';

  @override
  String get documentTipReadable => 'Every word and number can be read';

  @override
  String get documentTipFace => 'Your face straight on, nothing covering it';

  @override
  String get documentTipNoFilter => 'No filter, no sunglasses, no hat';

  @override
  String get documentsCheckProgress =>
      'See what is approved and what is still missing.';

  @override
  String get documentsOpen => 'Open my documents';

  @override
  String documentsProgress(int approved, int total) {
    return '$approved of $total required documents approved';
  }

  @override
  String get earned => 'Earned';

  @override
  String get earningsByDay => 'Earnings by day';

  @override
  String get helpAndSupport => 'Help and support';

  @override
  String get helpAndSupportSubtitle => 'Call TastyLife operations';

  @override
  String get supportSheetBody =>
      'Operations can help with your account, your pay or your documents. For a problem with a delivery, use Help on the delivery screen.';

  @override
  String get howYouArePaid => 'How you are paid';

  @override
  String get payoutScheduleNote =>
      'TastyLife pays what you earn, bonuses and deductions included, with each statement, to this account.';

  @override
  String get languageChoose => 'Choose your language';

  @override
  String get locationExplainerTitle => 'Allow your location';

  @override
  String get locationExplainerBody =>
      'TastyLife needs to know where you are to send you orders and guide you to them.';

  @override
  String get locationReasonOrders => 'Get orders from restaurants near you';

  @override
  String get locationReasonCustomers =>
      'Customers see you arrive with their order';

  @override
  String get locationReasonPrivacy =>
      'Your position is shared only while you are online';

  @override
  String get lookingForOrders => 'Looking for orders…';

  @override
  String get youAreOffline => 'You are offline';

  @override
  String get mapLocating => 'Finding your position…';

  @override
  String get mapUnavailable => 'Map unavailable';

  @override
  String get mapUnavailableBody =>
      'Orders still arrive, and Navigate opens your maps app.';

  @override
  String get seeEarnings => 'See all';

  @override
  String get statusOnline => 'Online';

  @override
  String get statusOnDelivery => 'On delivery';

  @override
  String get statOnlineTime => 'Online time';

  @override
  String get statAcceptance => 'Accepted';

  @override
  String get statRating => 'Rating';

  @override
  String durationHoursMinutes(int hours, int minutes) {
    return '$hours h $minutes min';
  }

  @override
  String durationMinutes(int minutes) {
    return '$minutes min';
  }

  @override
  String get ratingNone => 'No ratings yet';

  @override
  String ratingFrom(int count) {
    return '$count ratings';
  }

  @override
  String offerPickupEta(String distance, int minutes) {
    return '$distance away · about $minutes min';
  }

  @override
  String offerDropDistance(String distance) {
    return 'About $distance from the restaurant';
  }

  @override
  String offerArriveBy(String time) {
    return 'Arrive by $time';
  }

  @override
  String get message => 'Message';

  @override
  String get messageCustomer => 'Send the customer a message';

  @override
  String get messageRestaurant => 'Send the restaurant a message';

  @override
  String get quickMessagesTitle => 'Send a message';

  @override
  String get quickMessagesBody =>
      'Choose a message. It opens in your messages app, ready to send.';

  @override
  String get quickMsgOnWayToRestaurant =>
      'Hello, I am on my way to collect the order.';

  @override
  String get quickMsgAtRestaurant =>
      'Hello, I am at the restaurant for the order.';

  @override
  String get quickMsgOnWayToCustomer =>
      'Hello, I am on my way with your order.';

  @override
  String get quickMsgOutside => 'Hello, I am outside with your order.';

  @override
  String get quickMsgCannotFind =>
      'Hello, I cannot find the address. Can you help me?';

  @override
  String get writeOwnMessage => 'Write my own message';

  @override
  String couldNotMessage(String number) {
    return 'Could not open messages for $number.';
  }

  @override
  String get remoteMaintenanceTitle => 'The app is under maintenance';

  @override
  String remoteMaintenanceBack(String time) {
    return 'Expected back at $time';
  }

  @override
  String remoteSupport(String phone) {
    return 'Support: $phone';
  }

  @override
  String get remoteUpdateBody =>
      'This version of the driver app is no longer supported. Install the latest version from the store to keep receiving deliveries.';

  @override
  String get remoteUpdateAvailable =>
      'A new version of the driver app is available.';

  @override
  String get remoteUpdateNow => 'Update';

  @override
  String get remoteUpdateLater => 'Later';

  @override
  String get privacyTitle => 'Privacy choices';

  @override
  String get privacyIntro =>
      'Nothing is switched on unless you say so. You can change your mind at any time.';

  @override
  String get privacyReview => 'The wording changed. Check this choice again.';

  @override
  String get privacyAnalyticsTitle => 'Help improve the app';

  @override
  String get privacyAnalyticsBody =>
      'Share how you use the app (screens opened, errors), without your name, so we can fix problems.';

  @override
  String get privacyLocationTitle => 'Location when you are not working';

  @override
  String get privacyLocationBody =>
      'Let the app read your position in the background while you are offline, to suggest busy areas. During a delivery your position is always used: it is part of the work.';

  @override
  String get privacyPushTitle => 'Offers by notification';

  @override
  String get privacyPushBody =>
      'Bonuses, challenges and news from TastyLife, as notifications.';

  @override
  String get privacySmsTitle => 'Offers by SMS';

  @override
  String get privacySmsBody =>
      'Bonuses and news by text message to your number.';

  @override
  String get chatMessage => 'Message';

  @override
  String get chatWithCustomer => 'Write to the customer';

  @override
  String chatUnreadTooltip(int count) {
    return 'Messages from the customer: $count unread';
  }

  @override
  String get chatTheCustomer => 'The customer';

  @override
  String get chatTyping => 'typing…';

  @override
  String get chatUnavailable => 'Messages are not available right now.';

  @override
  String get chatClosed =>
      'Messages are possible during the delivery and up to 30 minutes after it.';

  @override
  String get chatEmpty =>
      'Write to the customer about the delivery, or tap a ready-made message.';

  @override
  String get chatWrite => 'Write a message';

  @override
  String get chatSend => 'Send';

  @override
  String get chatNotSent => 'Not sent. Tap to try again.';

  @override
  String get chatSending => 'Sending…';

  @override
  String get chatRead => 'Read';

  @override
  String get chatSent => 'Sent';

  @override
  String get chatMasked => 'A phone number or email was hidden.';

  @override
  String get analyticsAskTitle => 'Help improve the app?';

  @override
  String get analyticsAskYes => 'Yes, share';

  @override
  String get analyticsAskNo => 'No thanks';

  @override
  String get analyticsAskNote =>
      'You can change this at any time in Privacy choices.';

  @override
  String get demandShow => 'Show busy areas';

  @override
  String get demandHide => 'Hide busy areas';

  @override
  String get busyAreasTitle => 'Busy areas near you';

  @override
  String get busyAreasTitleCity => 'Busy areas in your city';

  @override
  String get busyAreasLoading => 'Looking for busy areas…';

  @override
  String get busyAreasNone =>
      'No busy areas right now. Look again in a few minutes.';

  @override
  String get busyAreasFailed =>
      'Busy areas could not be loaded. Pull down to try again.';

  @override
  String get busyAreaVeryBusy => 'Very busy';

  @override
  String get busyAreaBusy => 'Busy';

  @override
  String get busyAreaSome => 'Some orders';

  @override
  String get busyAreaNow => 'Busy now';

  @override
  String get busyAreaUsually => 'Usually busy at this hour';

  @override
  String busyAreaAway(String distance) {
    return '$distance away';
  }

  @override
  String busyAreasWaiting(int count) {
    return 'Orders waiting for a driver in the city: $count';
  }

  @override
  String get busyAreasLocationNote =>
      'Allow the app to use your location to see the nearest first. Your position stays on your phone for this.';

  @override
  String get busyAreasPrivacy =>
      'From where orders are collected. Nothing about customers is shown.';

  @override
  String get cashHandInTitle => 'Hand in cash';

  @override
  String cashHeldOfLimit(String held, String limit) {
    return '$held held of $limit';
  }

  @override
  String cashUsedPercent(int percent) {
    return '$percent percent of your cash limit used';
  }

  @override
  String get cashOrdersPaused =>
      'Cash orders are paused until you hand cash in. Orders paid by mobile money still come.';

  @override
  String get cashCloseToLimit =>
      'You are close to your cash limit. Hand cash in soon to keep getting cash orders.';

  @override
  String cashToHandInAmount(String amount) {
    return 'Hand in $amount to be back under the warning amount.';
  }

  @override
  String cashQuestions(String phone) {
    return 'Questions? Call $phone';
  }

  @override
  String payoutNextStatement(String date) {
    return 'Next statement: $date';
  }

  @override
  String payoutCoversWeek(String from, String to) {
    return 'For the week of $from to $to';
  }

  @override
  String payoutWithinDays(int days) {
    return 'The money is usually sent within $days days of the statement.';
  }

  @override
  String get payoutFollowsStatement =>
      'TastyLife sends the money after the statement is made.';

  @override
  String payoutWaiting(String amount, String number) {
    return '$amount on statement $number is waiting to be paid.';
  }

  @override
  String get foodIsReady => 'Food is ready';

  @override
  String offerPayWithTip(String tip, String total) {
    return '+ $tip tip · $total in all';
  }

  @override
  String cashCollectFirst(String amount) {
    return 'Collect $amount in cash first, then ask for the code.';
  }

  @override
  String cashCollectedConfirm(String amount) {
    return 'I collected $amount in cash';
  }

  @override
  String shiftOnNow(String time) {
    return 'On shift until $time';
  }

  @override
  String shiftNext(String day, String from, String to) {
    return 'Next shift: $day, $from – $to';
  }

  @override
  String get shiftToday => 'today';

  @override
  String get shiftTomorrow => 'tomorrow';

  @override
  String get shiftNoneBooked => 'No shift booked';

  @override
  String shiftOnlyDuring(String fleet) {
    return '$fleet sends you orders only during your booked shifts.';
  }

  @override
  String shiftMore(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count more shifts this week',
      one: '1 more shift this week',
    );
    return '$_temp0';
  }

  @override
  String get pickupCodeTitle => 'Pickup code';

  @override
  String get pickupCodeHint => 'Show it at the counter';

  @override
  String get chatTheRestaurant => 'The restaurant';

  @override
  String get chatWithRestaurant => 'Message the restaurant';

  @override
  String get callRestaurantInApp => 'Call the restaurant in the app';
  String get shiftRequestOpen => 'Swap a shift or ask for a day off';

  @override
  String shiftRequestsWaiting(String count) {
    return '$count request waiting for your company';
  }

  @override
  String get shiftRequestTitle => 'Swap a shift or ask for a day off';

  @override
  String shiftRequestIntro(String fleet) {
    return '$fleet answers in the app\'s messages.';
  }

  @override
  String get shiftRequestSwap => 'Give a shift away';

  @override
  String get shiftRequestDayOff => 'Day off';

  @override
  String get shiftRequestNoShifts => 'No booked shift to give away.';

  @override
  String get shiftRequestAlreadyAsked => 'Already asked';

  @override
  String get shiftRequestPickDay => 'Pick the day';

  @override
  String get shiftRequestNote => 'Why (optional)';

  @override
  String get shiftRequestSend => 'Send to my company';

  @override
  String get shiftRequestSending => 'Sending…';

  @override
  String get shiftRequestSent => 'Sent. Your company will answer in your messages.';

  @override
  String get shiftRequestYours => 'Your requests';

  @override
  String shiftRequestSwapLine(String date, String time) {
    return 'Give away $date at $time';
  }

  @override
  String shiftRequestDayOffLine(String day) {
    return 'Day off $day';
  }

  @override
  String get shiftRequestPending => 'Waiting for your company';

  @override
  String get shiftRequestApproved => 'Approved';

  @override
  String get shiftRequestDeclined => 'Declined';

  @override
  String get shiftRequestWithdrawn => 'Taken back';

  @override
  String get shiftRequestTakeBack => 'Take back';

  @override
  String get inboxTitle => 'Messages';

  @override
  String get inboxEmpty => 'No messages yet. Your company\'s messages and answers to your requests show here.';

  @override
  String inboxUnread(String count) {
    return '$count new';
  }

  @override
  String get companyYourCompany => 'Your delivery company';

  @override
  String companyCall(String phone) {
    return 'Call $phone';
  }

  @override
  String get companyPausedShort => 'Paused you for now';

  @override
  String companyPaused(String company) {
    return '$company paused you. You get no orders until they resume you.';
  }

  @override
  String companyPausedBecause(String company, String reason) {
    return '$company paused you: $reason. You get no orders until they resume you.';
  }

  @override
  String cashLastHandIn(String amount) {
    return 'Last hand-in recorded: $amount';
  }
}
