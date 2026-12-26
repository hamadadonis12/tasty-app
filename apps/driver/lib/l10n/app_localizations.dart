import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:intl/intl.dart' as intl;

import 'app_localizations_en.dart';
import 'app_localizations_fr.dart';
import 'app_localizations_ln.dart';
import 'app_localizations_lua.dart';
import 'app_localizations_sw.dart';

// ignore_for_file: type=lint

/// Callers can lookup localized strings with an instance of AppLocalizations
/// returned by `AppLocalizations.of(context)`.
///
/// Applications need to include `AppLocalizations.delegate()` in their app's
/// `localizationDelegates` list, and the locales they support in the app's
/// `supportedLocales` list. For example:
///
/// ```dart
/// import 'l10n/app_localizations.dart';
///
/// return MaterialApp(
///   localizationsDelegates: AppLocalizations.localizationsDelegates,
///   supportedLocales: AppLocalizations.supportedLocales,
///   home: MyApplicationHome(),
/// );
/// ```
///
/// ## Update pubspec.yaml
///
/// Please make sure to update your pubspec.yaml to include the following
/// packages:
///
/// ```yaml
/// dependencies:
///   # Internationalization support.
///   flutter_localizations:
///     sdk: flutter
///   intl: any # Use the pinned version from flutter_localizations
///
///   # Rest of dependencies
/// ```
///
/// ## iOS Applications
///
/// iOS applications define key application metadata, including supported
/// locales, in an Info.plist file that is built into the application bundle.
/// To configure the locales supported by your app, you’ll need to edit this
/// file.
///
/// First, open your project’s ios/Runner.xcworkspace Xcode workspace file.
/// Then, in the Project Navigator, open the Info.plist file under the Runner
/// project’s Runner folder.
///
/// Next, select the Information Property List item, select Add Item from the
/// Editor menu, then select Localizations from the pop-up menu.
///
/// Select and expand the newly-created Localizations item then, for each
/// locale your application supports, add a new item and select the locale
/// you wish to add from the pop-up menu in the Value field. This list should
/// be consistent with the languages listed in the AppLocalizations.supportedLocales
/// property.
abstract class AppLocalizations {
  AppLocalizations(String locale)
    : localeName = intl.Intl.canonicalizedLocale(locale.toString());

  final String localeName;

  static AppLocalizations of(BuildContext context) {
    return Localizations.of<AppLocalizations>(context, AppLocalizations)!;
  }

  static const LocalizationsDelegate<AppLocalizations> delegate =
      _AppLocalizationsDelegate();

  /// A list of this localizations delegate along with the default localizations
  /// delegates.
  ///
  /// Returns a list of localizations delegates containing this delegate along with
  /// GlobalMaterialLocalizations.delegate, GlobalCupertinoLocalizations.delegate,
  /// and GlobalWidgetsLocalizations.delegate.
  ///
  /// Additional delegates can be added by appending to this list in
  /// MaterialApp. This list does not have to be used at all if a custom list
  /// of delegates is preferred or required.
  static const List<LocalizationsDelegate<dynamic>> localizationsDelegates =
      <LocalizationsDelegate<dynamic>>[
        delegate,
        GlobalMaterialLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
      ];

  /// A list of this localizations delegate's supported locales.
  static const List<Locale> supportedLocales = <Locale>[
    Locale('en'),
    Locale('fr'),
    Locale('ln'),
    Locale('lua'),
    Locale('sw'),
  ];

  /// TastyLife Driver
  ///
  /// In en, this message translates to:
  /// **'TastyLife Driver'**
  String get appTitle;

  /// Something went wrong. Please try again.
  ///
  /// In en, this message translates to:
  /// **'Something went wrong. Please try again.'**
  String get networkError;

  /// The connection timed out. Check your signal and try again.
  ///
  /// In en, this message translates to:
  /// **'The connection timed out. Check your signal and try again.'**
  String get networkTimeout;

  /// No connection. We will keep trying.
  ///
  /// In en, this message translates to:
  /// **'No connection. We will keep trying.'**
  String get networkOffline;

  /// Sign-in did not work. Please try again.
  ///
  /// In en, this message translates to:
  /// **'Sign-in did not work. Please try again.'**
  String get signInNoSession;

  /// Customer
  ///
  /// In en, this message translates to:
  /// **'Customer'**
  String get customer;

  /// Customer address
  ///
  /// In en, this message translates to:
  /// **'Customer address'**
  String get customerAddress;

  /// Vehicle
  ///
  /// In en, this message translates to:
  /// **'Vehicle'**
  String get vehicle;

  /// Password
  ///
  /// In en, this message translates to:
  /// **'Password'**
  String get password;

  /// Hide password
  ///
  /// In en, this message translates to:
  /// **'Hide password'**
  String get hidePassword;

  /// Show password
  ///
  /// In en, this message translates to:
  /// **'Show password'**
  String get showPassword;

  /// Enter your password
  ///
  /// In en, this message translates to:
  /// **'Enter your password'**
  String get enterPassword;

  /// Sign in
  ///
  /// In en, this message translates to:
  /// **'Sign in'**
  String get signIn;

  /// Having trouble? Contact TastyLife operations.
  ///
  /// In en, this message translates to:
  /// **'Having trouble? Contact TastyLife operations.'**
  String get signInTrouble;

  /// Sign in with the phone number registered with TastyLife.
  ///
  /// In en, this message translates to:
  /// **'Sign in with the phone number registered with TastyLife.'**
  String get signInIntro;

  /// Phone number
  ///
  /// In en, this message translates to:
  /// **'Phone number'**
  String get phoneNumber;

  /// Enter your phone number
  ///
  /// In en, this message translates to:
  /// **'Enter your phone number'**
  String get enterPhone;

  /// Welcome
  ///
  /// In en, this message translates to:
  /// **'Welcome'**
  String get welcome;

  /// Hello, {name}
  ///
  /// In en, this message translates to:
  /// **'Hello, {name}'**
  String hello(String name);

  /// Account on hold
  ///
  /// In en, this message translates to:
  /// **'Account on hold'**
  String get accountOnHold;

  /// Verification in progress
  ///
  /// In en, this message translates to:
  /// **'Verification in progress'**
  String get verificationInProgress;

  /// You cannot go online until this is resolved.
  ///
  /// In en, this message translates to:
  /// **'You cannot go online until this is resolved.'**
  String get cannotGoOnline;

  /// Offline
  ///
  /// In en, this message translates to:
  /// **'Offline'**
  String get statusOffline;

  /// Online — waiting for an order
  ///
  /// In en, this message translates to:
  /// **'Online — waiting for an order'**
  String get statusOnlineWaiting;

  /// You will be offered orders near you. Keep the app open.
  ///
  /// In en, this message translates to:
  /// **'You will be offered orders near you. Keep the app open.'**
  String get onlineHint;

  /// Go online to start receiving orders.
  ///
  /// In en, this message translates to:
  /// **'Go online to start receiving orders.'**
  String get offlineHint;

  /// Go offline
  ///
  /// In en, this message translates to:
  /// **'Go offline'**
  String get goOffline;

  /// Go online
  ///
  /// In en, this message translates to:
  /// **'Go online'**
  String get goOnline;

  /// Location permission needed
  ///
  /// In en, this message translates to:
  /// **'Location permission needed'**
  String get locationPermissionNeeded;

  /// TastyLife needs your location to offer you nearby orders.
  ///
  /// In en, this message translates to:
  /// **'TastyLife needs your location to offer you nearby orders.'**
  String get locationPermissionNeededDetail;

  /// Location permission blocked
  ///
  /// In en, this message translates to:
  /// **'Location permission blocked'**
  String get locationBlocked;

  /// Open Settings and allow location for TastyLife Driver.
  ///
  /// In en, this message translates to:
  /// **'Open Settings and allow location for TastyLife Driver.'**
  String get locationBlockedDetail;

  /// Location is switched off
  ///
  /// In en, this message translates to:
  /// **'Location is switched off'**
  String get locationOff;

  /// Turn on location services to receive orders.
  ///
  /// In en, this message translates to:
  /// **'Turn on location services to receive orders.'**
  String get locationOffDetail;

  /// Looking for your location
  ///
  /// In en, this message translates to:
  /// **'Looking for your location'**
  String get locationSearching;

  /// We could not get a position. Move somewhere with a clearer view of the sky.
  ///
  /// In en, this message translates to:
  /// **'We could not get a position. Move somewhere with a clearer view of the sky.'**
  String get locationSearchingDetail;

  /// Location is out of date
  ///
  /// In en, this message translates to:
  /// **'Location is out of date'**
  String get locationStale;

  /// Your last position is too old to receive orders. Refresh to send a new one.
  ///
  /// In en, this message translates to:
  /// **'Your last position is too old to receive orders. Refresh to send a new one.'**
  String get locationStaleDetail;

  /// Location is up to date
  ///
  /// In en, this message translates to:
  /// **'Location is up to date'**
  String get locationFresh;

  /// Test location
  ///
  /// In en, this message translates to:
  /// **'Test location'**
  String get simulatedLocation;

  /// Refresh location
  ///
  /// In en, this message translates to:
  /// **'Refresh location'**
  String get refreshLocation;

  /// Earnings
  ///
  /// In en, this message translates to:
  /// **'Earnings'**
  String get earnings;

  /// Sign out
  ///
  /// In en, this message translates to:
  /// **'Sign out'**
  String get signOut;

  /// No connection. We will keep trying and update everything as soon as you are back.
  ///
  /// In en, this message translates to:
  /// **'No connection. We will keep trying and update everything as soon as you are back.'**
  String get offlineBanner;

  /// Estimated arrival
  ///
  /// In en, this message translates to:
  /// **'Estimated arrival'**
  String get estimatedArrival;

  /// Order
  ///
  /// In en, this message translates to:
  /// **'Order'**
  String get order;

  /// No special instructions
  ///
  /// In en, this message translates to:
  /// **'No special instructions'**
  String get noInstructions;

  /// You earn
  ///
  /// In en, this message translates to:
  /// **'You earn'**
  String get youEarn;

  /// On completion
  ///
  /// In en, this message translates to:
  /// **'On completion'**
  String get onCompletion;

  /// Current step
  ///
  /// In en, this message translates to:
  /// **'Current step'**
  String get currentStep;

  /// Deliver to
  ///
  /// In en, this message translates to:
  /// **'Deliver to'**
  String get deliverTo;

  /// Area
  ///
  /// In en, this message translates to:
  /// **'Area'**
  String get area;

  /// The full address appears once you have collected the order.
  ///
  /// In en, this message translates to:
  /// **'The full address appears once you have collected the order.'**
  String get fullAddressLater;

  /// Address
  ///
  /// In en, this message translates to:
  /// **'Address'**
  String get address;

  /// Instructions
  ///
  /// In en, this message translates to:
  /// **'Instructions'**
  String get instructions;

  /// Enter the customer code
  ///
  /// In en, this message translates to:
  /// **'Enter the customer code'**
  String get enterCustomerCode;

  /// Verification is locked after too many incorrect codes. Contact TastyLife operations to continue.
  ///
  /// In en, this message translates to:
  /// **'Verification is locked after too many incorrect codes. Contact TastyLife operations to continue.'**
  String get verificationLocked;

  /// Open the restaurant in Google Maps
  ///
  /// In en, this message translates to:
  /// **'Open the restaurant in Google Maps'**
  String get openRestaurantInMaps;

  /// Open the customer in Google Maps
  ///
  /// In en, this message translates to:
  /// **'Open the customer in Google Maps'**
  String get openCustomerInMaps;

  /// There is no map location for this stop yet.
  ///
  /// In en, this message translates to:
  /// **'There is no map location for this stop yet.'**
  String get noMapLocation;

  /// Google Maps could not be opened on this phone.
  ///
  /// In en, this message translates to:
  /// **'Google Maps could not be opened on this phone.'**
  String get mapsCouldNotOpen;

  /// Delivery
  ///
  /// In en, this message translates to:
  /// **'Delivery'**
  String get delivery;

  /// No connection. Your delivery is safe — it will update as soon as you are back.
  ///
  /// In en, this message translates to:
  /// **'No connection. Your delivery is safe — it will update as soon as you are back.'**
  String get offlineDeliverySafe;

  /// Pick up
  ///
  /// In en, this message translates to:
  /// **'Pick up'**
  String get pickUp;

  /// Restaurant
  ///
  /// In en, this message translates to:
  /// **'Restaurant'**
  String get restaurant;

  /// Recent deliveries
  ///
  /// In en, this message translates to:
  /// **'Recent deliveries'**
  String get recentDeliveries;

  /// No deliveries yet
  ///
  /// In en, this message translates to:
  /// **'No deliveries yet'**
  String get noDeliveriesYet;

  /// Completed deliveries will appear here.
  ///
  /// In en, this message translates to:
  /// **'Completed deliveries will appear here.'**
  String get completedDeliveriesAppear;

  /// Today
  ///
  /// In en, this message translates to:
  /// **'Today'**
  String get today;

  /// This week
  ///
  /// In en, this message translates to:
  /// **'This week'**
  String get thisWeek;

  /// Total earned
  ///
  /// In en, this message translates to:
  /// **'Total earned'**
  String get totalEarned;

  /// Customer code
  ///
  /// In en, this message translates to:
  /// **'Customer code'**
  String get customerCode;

  /// Ask the customer to read out the code from their app, then enter it here.
  ///
  /// In en, this message translates to:
  /// **'Ask the customer to read out the code from their app, then enter it here.'**
  String get customerCodeIntro;

  /// {count, plural, =1{1 attempt left} other{{count} attempts left}}
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 attempt left} other{{count} attempts left}}'**
  String attemptsLeft(int count);

  /// Confirm delivery
  ///
  /// In en, this message translates to:
  /// **'Confirm delivery'**
  String get confirmDelivery;

  /// Not now
  ///
  /// In en, this message translates to:
  /// **'Not now'**
  String get notNow;

  /// Distance from the restaurant
  ///
  /// In en, this message translates to:
  /// **'Distance from the restaurant'**
  String get distanceFromRestaurant;

  /// {count, plural, =1{1 zone} other{{count} zones}}
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 zone} other{{count} zones}}'**
  String zones(int count);

  /// Distances and times are estimates. The full address appears once you collect the order.
  ///
  /// In en, this message translates to:
  /// **'Distances and times are estimates. The full address appears once you collect the order.'**
  String get offerEstimateNote;

  /// Items
  ///
  /// In en, this message translates to:
  /// **'Items'**
  String get items;

  /// Reference
  ///
  /// In en, this message translates to:
  /// **'Reference'**
  String get reference;

  /// Accept order
  ///
  /// In en, this message translates to:
  /// **'Accept order'**
  String get acceptOrder;

  /// Decline
  ///
  /// In en, this message translates to:
  /// **'Decline'**
  String get decline;

  /// New order
  ///
  /// In en, this message translates to:
  /// **'New order'**
  String get newOrder;

  /// Kitchen needs about
  ///
  /// In en, this message translates to:
  /// **'Kitchen needs about'**
  String get kitchenNeedsAbout;

  /// {count} min
  ///
  /// In en, this message translates to:
  /// **'{count} min'**
  String minutes(int count);

  /// That offer expired.
  ///
  /// In en, this message translates to:
  /// **'That offer expired.'**
  String get offerExpired;

  /// Your session has ended
  ///
  /// In en, this message translates to:
  /// **'Your session has ended'**
  String get sessionEnded;

  /// Please sign in again to continue.
  ///
  /// In en, this message translates to:
  /// **'Please sign in again to continue.'**
  String get signInAgain;

  /// TastyLife keeps your delivery open while you navigate. Your position may stop updating while you are in Google Maps — it is sent again as soon as you come back.
  ///
  /// In en, this message translates to:
  /// **'TastyLife keeps your delivery open while you navigate. Your position may stop updating while you are in Google Maps — it is sent again as soon as you come back.'**
  String get navigationLimitation;

  /// Dismiss
  ///
  /// In en, this message translates to:
  /// **'Dismiss'**
  String get dismiss;

  /// {seconds} seconds left to respond
  ///
  /// In en, this message translates to:
  /// **'{seconds} seconds left to respond'**
  String secondsToRespond(int seconds);

  /// Estimate only. {detail}
  ///
  /// In en, this message translates to:
  /// **'Estimate only. {detail}'**
  String estimateOnly(String detail);

  /// Travel times are estimates.
  ///
  /// In en, this message translates to:
  /// **'Travel times are estimates.'**
  String get travelApproximate;

  /// Times are estimates.
  ///
  /// In en, this message translates to:
  /// **'Times are estimates.'**
  String get estimatedNotRouting;

  /// Language
  ///
  /// In en, this message translates to:
  /// **'Language'**
  String get language;

  /// 1 delivery
  ///
  /// In en, this message translates to:
  /// **'1 delivery'**
  String get oneDelivery;

  /// {count} deliveries
  ///
  /// In en, this message translates to:
  /// **'{count} deliveries'**
  String manyDeliveries(int count);

  /// Delivered. You earned {amount}.
  ///
  /// In en, this message translates to:
  /// **'Delivered. You earned {amount}.'**
  String deliveredEarned(String amount);

  /// Load more
  ///
  /// In en, this message translates to:
  /// **'Load more'**
  String get loadMore;

  /// Please update the app
  ///
  /// In en, this message translates to:
  /// **'Please update the app'**
  String get updateRequiredTitle;

  /// This version of TastyLife Driver is no longer supported. Install the latest version from the store to keep working.
  ///
  /// In en, this message translates to:
  /// **'This version of TastyLife Driver is no longer supported. Install the latest version from the store to keep working.'**
  String get updateRequiredBody;

  /// Call the restaurant
  ///
  /// In en, this message translates to:
  /// **'Call the restaurant'**
  String get callRestaurant;

  /// Call the customer
  ///
  /// In en, this message translates to:
  /// **'Call the customer'**
  String get callCustomer;

  /// Call operations
  ///
  /// In en, this message translates to:
  /// **'Call operations'**
  String get callOperations;

  /// Ask operations for help
  ///
  /// In en, this message translates to:
  /// **'Ask operations for help'**
  String get askOperationsForHelp;

  /// Operations have been told
  ///
  /// In en, this message translates to:
  /// **'Operations have been told'**
  String get helpRequested;

  /// Customer cannot show the code?
  ///
  /// In en, this message translates to:
  /// **'Customer cannot show the code?'**
  String get handoverStuck;

  /// The code is locked after too many tries. Operations can unlock it.
  ///
  /// In en, this message translates to:
  /// **'The code is locked after too many tries. Operations can unlock it.'**
  String get handoverStuckLocked;

  /// This phone cannot place the call. The number is {number}.
  ///
  /// In en, this message translates to:
  /// **'This phone cannot place the call. The number is {number}.'**
  String couldNotCall(String number);

  /// Collect in cash
  ///
  /// In en, this message translates to:
  /// **'Collect in cash'**
  String get cashToCollect;

  /// New driver? Apply to drive
  ///
  /// In en, this message translates to:
  /// **'New driver? Apply to drive'**
  String get applyToDrive;

  /// Full name
  ///
  /// In en, this message translates to:
  /// **'Full name'**
  String get fullName;

  /// Enter your full name.
  ///
  /// In en, this message translates to:
  /// **'Enter your full name.'**
  String get enterYourName;

  /// Mobile number
  ///
  /// In en, this message translates to:
  /// **'Mobile number'**
  String get mobileNumber;

  /// Enter your mobile number.
  ///
  /// In en, this message translates to:
  /// **'Enter your mobile number.'**
  String get enterYourPhone;

  /// Email (optional)
  ///
  /// In en, this message translates to:
  /// **'Email (optional)'**
  String get emailOptional;

  /// Choose a password
  ///
  /// In en, this message translates to:
  /// **'Choose a password'**
  String get choosePassword;

  /// At least 12 characters, with letters and numbers.
  ///
  /// In en, this message translates to:
  /// **'At least 12 characters, with letters and numbers.'**
  String get passwordRule;

  /// Motorbike
  ///
  /// In en, this message translates to:
  /// **'Motorbike'**
  String get vehicleMoto;

  /// Bicycle
  ///
  /// In en, this message translates to:
  /// **'Bicycle'**
  String get vehicleBicycle;

  /// Car
  ///
  /// In en, this message translates to:
  /// **'Car'**
  String get vehicleCar;

  /// Number plate (optional)
  ///
  /// In en, this message translates to:
  /// **'Number plate (optional)'**
  String get plateOptional;

  /// Vehicle model (optional)
  ///
  /// In en, this message translates to:
  /// **'Vehicle model (optional)'**
  String get vehicleModelOptional;

  /// Send me a code
  ///
  /// In en, this message translates to:
  /// **'Send me a code'**
  String get sendCode;

  /// We sent a code to your phone by text message. Enter it to create your account.
  ///
  /// In en, this message translates to:
  /// **'We sent a code to your phone by text message. Enter it to create your account.'**
  String get codeSentToPhone;

  /// Code
  ///
  /// In en, this message translates to:
  /// **'Code'**
  String get code;

  /// Create my account
  ///
  /// In en, this message translates to:
  /// **'Create my account'**
  String get createAccount;

  /// My documents
  ///
  /// In en, this message translates to:
  /// **'My documents'**
  String get myDocuments;

  /// Send a clear photo of each document. TastyLife checks them before you can go online.
  ///
  /// In en, this message translates to:
  /// **'Send a clear photo of each document. TastyLife checks them before you can go online.'**
  String get documentsIntro;

  /// The camera or photos could not be opened.
  ///
  /// In en, this message translates to:
  /// **'The camera or photos could not be opened.'**
  String get couldNotOpenCamera;

  /// Identity card
  ///
  /// In en, this message translates to:
  /// **'Identity card'**
  String get documentIdCard;

  /// Driving licence
  ///
  /// In en, this message translates to:
  /// **'Driving licence'**
  String get documentLicence;

  /// Photo of you
  ///
  /// In en, this message translates to:
  /// **'Photo of you'**
  String get documentPhoto;

  /// Insurance (optional)
  ///
  /// In en, this message translates to:
  /// **'Insurance (optional)'**
  String get documentInsurance;

  /// Approved
  ///
  /// In en, this message translates to:
  /// **'Approved'**
  String get documentApproved;

  /// Refused - please send it again
  ///
  /// In en, this message translates to:
  /// **'Refused - please send it again'**
  String get documentRejected;

  /// Sent - being checked
  ///
  /// In en, this message translates to:
  /// **'Sent - being checked'**
  String get documentWaiting;

  /// Not sent yet
  ///
  /// In en, this message translates to:
  /// **'Not sent yet'**
  String get documentNotSent;

  /// Take a photo
  ///
  /// In en, this message translates to:
  /// **'Take a photo'**
  String get takePhoto;

  /// Choose from photos
  ///
  /// In en, this message translates to:
  /// **'Choose from photos'**
  String get chooseFromPhotos;

  /// Delivery {reference} was cancelled.
  ///
  /// In en, this message translates to:
  /// **'Delivery {reference} was cancelled.'**
  String deliveryCancelled(String reference);

  /// Delivery {reference} was given to another driver.
  ///
  /// In en, this message translates to:
  /// **'Delivery {reference} was given to another driver.'**
  String deliveryReassigned(String reference);

  /// Reason: {reason}
  ///
  /// In en, this message translates to:
  /// **'Reason: {reason}'**
  String endedReason(String reason);

  /// You have the food. Keep it safe and call operations for what to do with it.
  ///
  /// In en, this message translates to:
  /// **'You have the food. Keep it safe and call operations for what to do with it.'**
  String get endedWithFood;

  /// Understood
  ///
  /// In en, this message translates to:
  /// **'Understood'**
  String get understood;

  /// This month
  ///
  /// In en, this message translates to:
  /// **'This month'**
  String get thisMonth;

  /// Earnings could not be loaded.
  ///
  /// In en, this message translates to:
  /// **'Earnings could not be loaded.'**
  String get earningsLoadFailed;

  /// Pull down to try again.
  ///
  /// In en, this message translates to:
  /// **'Pull down to try again.'**
  String get pullToRetry;

  /// Your location is needed to go online. Turn it on, then try again.
  ///
  /// In en, this message translates to:
  /// **'Your location is needed to go online. Turn it on, then try again.'**
  String get locationNeededToGoOnline;

  /// Open settings
  ///
  /// In en, this message translates to:
  /// **'Open settings'**
  String get openSettings;

  /// Forgot password?
  ///
  /// In en, this message translates to:
  /// **'Forgot password?'**
  String get forgotPassword;

  /// Enter the phone number you sign in with. We will text you a code.
  ///
  /// In en, this message translates to:
  /// **'Enter the phone number you sign in with. We will text you a code.'**
  String get forgotPasswordIntro;

  /// If this number belongs to a driver, a code is on its way. Enter it and choose a new password.
  ///
  /// In en, this message translates to:
  /// **'If this number belongs to a driver, a code is on its way. Enter it and choose a new password.'**
  String get forgotPasswordCodeSent;

  /// Code from the SMS
  ///
  /// In en, this message translates to:
  /// **'Code from the SMS'**
  String get smsCode;

  /// New password
  ///
  /// In en, this message translates to:
  /// **'New password'**
  String get newPassword;

  /// Set new password
  ///
  /// In en, this message translates to:
  /// **'Set new password'**
  String get setNewPassword;

  /// Your password is set. Sign in with it now.
  ///
  /// In en, this message translates to:
  /// **'Your password is set. Sign in with it now.'**
  String get passwordResetDone;

  /// Enter the code from your authenticator app.
  ///
  /// In en, this message translates to:
  /// **'Enter the code from your authenticator app.'**
  String get twoStepCodeNeeded;

  /// Two-step sign-in
  ///
  /// In en, this message translates to:
  /// **'Two-step sign-in'**
  String get twoStepTitle;

  /// Code from the app, or a recovery code
  ///
  /// In en, this message translates to:
  /// **'Code from the app, or a recovery code'**
  String get twoStepCodeLabel;

  /// Enter the code
  ///
  /// In en, this message translates to:
  /// **'Enter the code'**
  String get twoStepEnterCode;

  /// Confirm
  ///
  /// In en, this message translates to:
  /// **'Confirm'**
  String get twoStepConfirm;

  /// Back to phone and password
  ///
  /// In en, this message translates to:
  /// **'Back to phone and password'**
  String get twoStepStartAgain;

  /// Not sent: {message}
  ///
  /// In en, this message translates to:
  /// **'Not sent: {message}'**
  String pendingActionRefused(String message);

  /// Waiting for signal
  ///
  /// In en, this message translates to:
  /// **'Waiting for signal'**
  String get pendingTitle;

  /// Saved on this phone. Sent automatically, in this order, as soon as there is signal. The delivery is not updated until then.
  ///
  /// In en, this message translates to:
  /// **'Saved on this phone. Sent automatically, in this order, as soon as there is signal. The delivery is not updated until then.'**
  String get pendingExplain;

  /// Sending…
  ///
  /// In en, this message translates to:
  /// **'Sending…'**
  String get pendingSending;

  /// Try now
  ///
  /// In en, this message translates to:
  /// **'Try now'**
  String get pendingSendNow;

  /// Customer’s code
  ///
  /// In en, this message translates to:
  /// **'Customer’s code'**
  String get pendingHandover;

  /// Request for help
  ///
  /// In en, this message translates to:
  /// **'Request for help'**
  String get pendingHelp;

  /// Next step
  ///
  /// In en, this message translates to:
  /// **'Next step'**
  String get pendingStage;

  /// No signal. The code is saved and will be sent as soon as there is signal. The delivery is not confirmed yet.
  ///
  /// In en, this message translates to:
  /// **'No signal. The code is saved and will be sent as soon as there is signal. The delivery is not confirmed yet.'**
  String get handoverCodeSaved;

  /// I can't hand this order over
  ///
  /// In en, this message translates to:
  /// **'I can\'t hand this order over'**
  String get cannotDeliver;

  /// What went wrong?
  ///
  /// In en, this message translates to:
  /// **'What went wrong?'**
  String get failedTitle;

  /// TastyLife support will contact the customer. You will be told what to do with the food.
  ///
  /// In en, this message translates to:
  /// **'TastyLife support will contact the customer. You will be told what to do with the food.'**
  String get failedIntro;

  /// The customer cannot be reached
  ///
  /// In en, this message translates to:
  /// **'The customer cannot be reached'**
  String get failedReasonUnreachable;

  /// The address is wrong
  ///
  /// In en, this message translates to:
  /// **'The address is wrong'**
  String get failedReasonWrongAddress;

  /// The customer refused the order
  ///
  /// In en, this message translates to:
  /// **'The customer refused the order'**
  String get failedReasonRefused;

  /// It is not safe to deliver here
  ///
  /// In en, this message translates to:
  /// **'It is not safe to deliver here'**
  String get failedReasonUnsafe;

  /// Something else
  ///
  /// In en, this message translates to:
  /// **'Something else'**
  String get failedReasonOther;

  /// Keep trying to reach the customer until {time}.
  ///
  /// In en, this message translates to:
  /// **'Keep trying to reach the customer until {time}.'**
  String failedWaitUntil(String time);

  /// What happened (optional)
  ///
  /// In en, this message translates to:
  /// **'What happened (optional)'**
  String get failedNote;

  /// Take a photo of where you are
  ///
  /// In en, this message translates to:
  /// **'Take a photo of where you are'**
  String get failedPhoto;

  /// Photo added
  ///
  /// In en, this message translates to:
  /// **'Photo added'**
  String get failedPhotoAdded;

  /// A photo is needed for this reason.
  ///
  /// In en, this message translates to:
  /// **'A photo is needed for this reason.'**
  String get failedPhotoNeeded;

  /// Report and finish
  ///
  /// In en, this message translates to:
  /// **'Report and finish'**
  String get failedSubmit;

  /// Expires {date}
  ///
  /// In en, this message translates to:
  /// **'Expires {date}'**
  String documentExpires(String date);

  /// Renew my documents
  ///
  /// In en, this message translates to:
  /// **'Renew my documents'**
  String get documentsRenew;

  /// A required document has expired. Send the renewed one to go online again.
  ///
  /// In en, this message translates to:
  /// **'A required document has expired. Send the renewed one to go online again.'**
  String get documentsExpiredBanner;

  /// A document expires soon. Send the renewed one in time to keep receiving orders.
  ///
  /// In en, this message translates to:
  /// **'A document expires soon. Send the renewed one in time to keep receiving orders.'**
  String get documentsExpiringBanner;

  /// Notifications are off for this app, so new offers cannot ring while it is closed. Turn them on to keep receiving orders.
  ///
  /// In en, this message translates to:
  /// **'Notifications are off for this app, so new offers cannot ring while it is closed. Turn them on to keep receiving orders.'**
  String get offerAlertsOff;

  /// Let new offers light up your screen: allow full-screen notifications, so an offer shows even when your phone is locked.
  ///
  /// In en, this message translates to:
  /// **'Let new offers light up your screen: allow full-screen notifications, so an offer shows even when your phone is locked.'**
  String get offerAlertsNotFullScreen;

  /// Allow full screen
  ///
  /// In en, this message translates to:
  /// **'Allow full screen'**
  String get offerAlertsAllow;

  /// No connection
  ///
  /// In en, this message translates to:
  /// **'No connection'**
  String get waitingForSignalTitle;

  /// You are still signed in. Your account opens as soon as the signal returns.
  ///
  /// In en, this message translates to:
  /// **'You are still signed in. Your account opens as soon as the signal returns.'**
  String get waitingForSignalBody;

  /// Try again
  ///
  /// In en, this message translates to:
  /// **'Try again'**
  String get tryAgain;

  /// In this period
  ///
  /// In en, this message translates to:
  /// **'In this period'**
  String get earningsInPeriod;

  /// Nothing earned in this period yet
  ///
  /// In en, this message translates to:
  /// **'Nothing earned in this period yet'**
  String get earningsNothingInPeriod;

  /// Each delivery you complete appears here with its fee.
  ///
  /// In en, this message translates to:
  /// **'Each delivery you complete appears here with its fee.'**
  String get earningsNothingInPeriodBody;

  /// From deliveries: {amount}
  ///
  /// In en, this message translates to:
  /// **'From deliveries: {amount}'**
  String earningsFromDeliveries(String amount);

  /// Adjustments: {amount}
  ///
  /// In en, this message translates to:
  /// **'Adjustments: {amount}'**
  String earningsFromAdjustments(String amount);

  /// Also earned: {amount}
  ///
  /// In en, this message translates to:
  /// **'Also earned: {amount}'**
  String earningsAlsoEarned(String amount);

  /// Base fee {amount}
  ///
  /// In en, this message translates to:
  /// **'Base fee {amount}'**
  String earningsBaseFee(String amount);

  /// Distance {amount}
  ///
  /// In en, this message translates to:
  /// **'Distance {amount}'**
  String earningsDistanceFee(String amount);

  /// Adjustments
  ///
  /// In en, this message translates to:
  /// **'Adjustments'**
  String get earningsAdjustmentsTitle;

  /// Your past deliveries could not be loaded.
  ///
  /// In en, this message translates to:
  /// **'Your past deliveries could not be loaded.'**
  String get historyLoadFailed;

  /// Cash you hold for TastyLife: {amount}
  ///
  /// In en, this message translates to:
  /// **'Cash you hold for TastyLife: {amount}'**
  String earningsCashYouHold(String amount);

  /// Hand it in at the office. What you have not handed in is taken off your next payments, up to what you earn.
  ///
  /// In en, this message translates to:
  /// **'Hand it in at the office. What you have not handed in is taken off your next payments, up to what you earn.'**
  String get earningsCashYouHoldBody;

  /// Photo of the hand-over (optional)
  ///
  /// In en, this message translates to:
  /// **'Photo of the hand-over (optional)'**
  String get proofPhotoOptional;

  /// Take a photo of the hand-over
  ///
  /// In en, this message translates to:
  /// **'Take a photo of the hand-over'**
  String get proofPhotoRequired;

  /// Photo taken. Tap to take another.
  ///
  /// In en, this message translates to:
  /// **'Photo taken. Tap to take another.'**
  String get proofPhotoTaken;

  /// Take the photo first: a photo is needed with every delivery here.
  ///
  /// In en, this message translates to:
  /// **'Take the photo first: a photo is needed with every delivery here.'**
  String get proofPhotoNeededFirst;

  /// Only TastyLife support sees it, and the customer if you leave the order at the door. Your location is removed from it.
  ///
  /// In en, this message translates to:
  /// **'Only TastyLife support sees it, and the customer if you leave the order at the door. Your location is removed from it.'**
  String get proofPhotoPrivate;

  /// Leave at the door
  ///
  /// In en, this message translates to:
  /// **'Leave at the door'**
  String get leaveAtDoor;

  /// The customer asked for it to be left at the door. Take a photo of it there; no code is needed.
  ///
  /// In en, this message translates to:
  /// **'The customer asked for it to be left at the door. Take a photo of it there; no code is needed.'**
  String get leaveAtDoorHint;

  /// Left at the door. The customer can see your photo.
  ///
  /// In en, this message translates to:
  /// **'Left at the door. The customer can see your photo.'**
  String get leftAtDoorDone;

  /// Tip from the customer (yours)
  ///
  /// In en, this message translates to:
  /// **'Tip from the customer (yours)'**
  String get tipFromCustomer;

  /// Includes the tip of {amount}
  ///
  /// In en, this message translates to:
  /// **'Includes the tip of {amount}'**
  String tipInCashToCollect(String amount);

  /// Tips
  ///
  /// In en, this message translates to:
  /// **'Tips'**
  String get earningsTips;

  /// + {amount} tip
  ///
  /// In en, this message translates to:
  /// **'+ {amount} tip'**
  String earningsTipEntry(String amount);

  /// Also on this trip
  ///
  /// In en, this message translates to:
  /// **'Also on this trip'**
  String get alsoOnThisTrip;

  /// A second order on your way: it joins {reference}. That customer waits about {minutes} min more.
  ///
  /// In en, this message translates to:
  /// **'A second order on your way: it joins {reference}. That customer waits about {minutes} min more.'**
  String groupedOffer(String reference, int minutes);

  /// A second order on your way: it joins {reference}.
  ///
  /// In en, this message translates to:
  /// **'A second order on your way: it joins {reference}.'**
  String groupedOfferPlain(String reference);

  /// Driver terms
  ///
  /// In en, this message translates to:
  /// **'Driver terms'**
  String get driverTermsTitle;

  /// Read the terms you work under. You need to accept them to go online.
  ///
  /// In en, this message translates to:
  /// **'Read the terms you work under. You need to accept them to go online.'**
  String get driverTermsIntro;

  /// Version {version}
  ///
  /// In en, this message translates to:
  /// **'Version {version}'**
  String driverTermsVersion(String version);

  /// I have read and accept these terms
  ///
  /// In en, this message translates to:
  /// **'I have read and accept these terms'**
  String get acceptDriverTerms;

  /// You have accepted these terms.
  ///
  /// In en, this message translates to:
  /// **'You have accepted these terms.'**
  String get driverTermsAccepted;

  /// There are no terms to accept yet.
  ///
  /// In en, this message translates to:
  /// **'There are no terms to accept yet.'**
  String get driverTermsNone;

  /// New driver terms: read and accept them to go online.
  ///
  /// In en, this message translates to:
  /// **'New driver terms: read and accept them to go online.'**
  String get driverTermsBanner;

  /// Read the terms
  ///
  /// In en, this message translates to:
  /// **'Read the terms'**
  String get driverTermsRead;

  /// Where I am paid
  ///
  /// In en, this message translates to:
  /// **'Where I am paid'**
  String get payoutTitle;

  /// Your earnings are paid to this account. A new one is checked by TastyLife and used {hours} hours after the change at the earliest.
  ///
  /// In en, this message translates to:
  /// **'Your earnings are paid to this account. A new one is checked by TastyLife and used {hours} hours after the change at the earliest.'**
  String payoutIntro(int hours);

  /// Paid to
  ///
  /// In en, this message translates to:
  /// **'Paid to'**
  String get payoutInUse;

  /// No account checked yet. Add one so you can be paid.
  ///
  /// In en, this message translates to:
  /// **'No account checked yet. Add one so you can be paid.'**
  String get payoutNone;

  /// {label} is waiting for TastyLife to check it.
  ///
  /// In en, this message translates to:
  /// **'{label} is waiting for TastyLife to check it.'**
  String payoutWaitingCheck(String label);

  /// {label} is checked and will be used from {date}.
  ///
  /// In en, this message translates to:
  /// **'{label} is checked and will be used from {date}.'**
  String payoutWaitingHold(String label, String date);

  /// {label} was not accepted: {reason}
  ///
  /// In en, this message translates to:
  /// **'{label} was not accepted: {reason}'**
  String payoutRejected(String label, String reason);

  /// Change payout account
  ///
  /// In en, this message translates to:
  /// **'Change payout account'**
  String get payoutChange;

  /// Mobile money
  ///
  /// In en, this message translates to:
  /// **'Mobile money'**
  String get payoutMobileMoney;

  /// Bank account
  ///
  /// In en, this message translates to:
  /// **'Bank account'**
  String get payoutBank;

  /// Network
  ///
  /// In en, this message translates to:
  /// **'Network'**
  String get payoutNetwork;

  /// Mobile money number
  ///
  /// In en, this message translates to:
  /// **'Mobile money number'**
  String get payoutPhone;

  /// Bank
  ///
  /// In en, this message translates to:
  /// **'Bank'**
  String get payoutBankName;

  /// Account number
  ///
  /// In en, this message translates to:
  /// **'Account number'**
  String get payoutAccountNumber;

  /// Name on the account
  ///
  /// In en, this message translates to:
  /// **'Name on the account'**
  String get payoutHolderName;

  /// Send for checking
  ///
  /// In en, this message translates to:
  /// **'Send for checking'**
  String get payoutSave;

  /// Sent. TastyLife will check it; until then you are paid to your current account.
  ///
  /// In en, this message translates to:
  /// **'Sent. TastyLife will check it; until then you are paid to your current account.'**
  String get payoutSent;

  /// Fill in every field.
  ///
  /// In en, this message translates to:
  /// **'Fill in every field.'**
  String get payoutFillAll;

  /// Open the menu
  ///
  /// In en, this message translates to:
  /// **'Open the menu'**
  String get openMenu;

  /// The line on the map goes straight to the stop; it is not the road route. Use Navigate for that.
  ///
  /// In en, this message translates to:
  /// **'The line on the map goes straight to the stop; it is not the road route. Use Navigate for that.'**
  String get mapStraightLine;

  /// Your position is not known yet.
  ///
  /// In en, this message translates to:
  /// **'Your position is not known yet.'**
  String get mapNoPosition;

  /// You
  ///
  /// In en, this message translates to:
  /// **'You'**
  String get mapYou;

  /// Navigate
  ///
  /// In en, this message translates to:
  /// **'Navigate'**
  String get navigate;

  /// Call
  ///
  /// In en, this message translates to:
  /// **'Call'**
  String get call;

  /// Help
  ///
  /// In en, this message translates to:
  /// **'Help'**
  String get help;

  /// Help with this delivery
  ///
  /// In en, this message translates to:
  /// **'Help with this delivery'**
  String get helpTitle;

  /// Open in Waze instead
  ///
  /// In en, this message translates to:
  /// **'Open in Waze instead'**
  String get openInWaze;

  /// Waze could not be opened on this phone.
  ///
  /// In en, this message translates to:
  /// **'Waze could not be opened on this phone.'**
  String get wazeCouldNotOpen;

  /// Go to the restaurant
  ///
  /// In en, this message translates to:
  /// **'Go to the restaurant'**
  String get stepGoToRestaurant;

  /// At the restaurant
  ///
  /// In en, this message translates to:
  /// **'At the restaurant'**
  String get stepAtRestaurant;

  /// Picked up
  ///
  /// In en, this message translates to:
  /// **'Picked up'**
  String get stepPickedUp;

  /// Go to the customer
  ///
  /// In en, this message translates to:
  /// **'Go to the customer'**
  String get stepGoToCustomer;

  /// Arrived
  ///
  /// In en, this message translates to:
  /// **'Arrived'**
  String get stepArrived;

  /// Handover code
  ///
  /// In en, this message translates to:
  /// **'Handover code'**
  String get stepHandoverCode;

  /// Step {current} of {total}: {name}
  ///
  /// In en, this message translates to:
  /// **'Step {current} of {total}: {name}'**
  String stepProgress(int current, int total, String name);

  /// Swipe to confirm
  ///
  /// In en, this message translates to:
  /// **'Swipe to confirm'**
  String get swipeToConfirm;

  /// Show details
  ///
  /// In en, this message translates to:
  /// **'Show details'**
  String get showDetails;

  /// Hide details
  ///
  /// In en, this message translates to:
  /// **'Hide details'**
  String get hideDetails;

  /// {distance} from you, in a straight line
  ///
  /// In en, this message translates to:
  /// **'{distance} from you, in a straight line'**
  String offerPickupDistance(String distance);

  /// Call the customer in the app (free)
  ///
  /// In en, this message translates to:
  /// **'Call the customer in the app (free)'**
  String get callCustomerInApp;

  /// Calling {name}…
  ///
  /// In en, this message translates to:
  /// **'Calling {name}…'**
  String callCalling(String name);

  /// {name} is calling
  ///
  /// In en, this message translates to:
  /// **'{name} is calling'**
  String callIsCalling(String name);

  /// Connecting…
  ///
  /// In en, this message translates to:
  /// **'Connecting…'**
  String get callConnecting;

  /// Reconnecting…
  ///
  /// In en, this message translates to:
  /// **'Reconnecting…'**
  String get callReconnecting;

  /// Poor connection: the sound may cut out.
  ///
  /// In en, this message translates to:
  /// **'Poor connection: the sound may cut out.'**
  String get callPoorNetwork;

  /// Calls may not connect on mobile data right now.
  ///
  /// In en, this message translates to:
  /// **'Calls may not connect on mobile data right now.'**
  String get callNoRelay;

  /// Free call over the internet. Phone numbers stay private.
  ///
  /// In en, this message translates to:
  /// **'Free call over the internet. Phone numbers stay private.'**
  String get callPrivateNote;

  /// Answer
  ///
  /// In en, this message translates to:
  /// **'Answer'**
  String get callAnswer;

  /// Decline
  ///
  /// In en, this message translates to:
  /// **'Decline'**
  String get callDecline;

  /// Mute
  ///
  /// In en, this message translates to:
  /// **'Mute'**
  String get callMute;

  /// Unmute
  ///
  /// In en, this message translates to:
  /// **'Unmute'**
  String get callUnmute;

  /// Speaker
  ///
  /// In en, this message translates to:
  /// **'Speaker'**
  String get callSpeaker;

  /// End
  ///
  /// In en, this message translates to:
  /// **'End'**
  String get callHangUp;

  /// Close
  ///
  /// In en, this message translates to:
  /// **'Close'**
  String get callClose;

  /// Call by phone instead
  ///
  /// In en, this message translates to:
  /// **'Call by phone instead'**
  String get callByPhone;

  /// The customer
  ///
  /// In en, this message translates to:
  /// **'The customer'**
  String get callTheCustomer;

  /// Call ended
  ///
  /// In en, this message translates to:
  /// **'Call ended'**
  String get callEndedHungUp;

  /// The other person hung up.
  ///
  /// In en, this message translates to:
  /// **'The other person hung up.'**
  String get callEndedByOther;

  /// Call declined
  ///
  /// In en, this message translates to:
  /// **'Call declined'**
  String get callEndedDeclined;

  /// Your call was declined.
  ///
  /// In en, this message translates to:
  /// **'Your call was declined.'**
  String get callEndedRemoteDeclined;

  /// No answer.
  ///
  /// In en, this message translates to:
  /// **'No answer.'**
  String get callEndedNoAnswer;

  /// Missed call
  ///
  /// In en, this message translates to:
  /// **'Missed call'**
  String get callEndedMissed;

  /// The caller hung up.
  ///
  /// In en, this message translates to:
  /// **'The caller hung up.'**
  String get callEndedCancelled;

  /// The call could not connect. Check your signal and try again.
  ///
  /// In en, this message translates to:
  /// **'The call could not connect. Check your signal and try again.'**
  String get callEndedFailed;

  /// Calls are not available right now.
  ///
  /// In en, this message translates to:
  /// **'Calls are not available right now.'**
  String get callEndedUnavailable;

  /// Allow the microphone in your phone settings to make calls.
  ///
  /// In en, this message translates to:
  /// **'Allow the microphone in your phone settings to make calls.'**
  String get callEndedMicrophone;

  /// Allow location
  ///
  /// In en, this message translates to:
  /// **'Allow location'**
  String get allowLocation;

  /// TastyLife Driver · version {version}
  ///
  /// In en, this message translates to:
  /// **'TastyLife Driver · version {version}'**
  String appVersionLabel(String version);

  /// Delivery fees
  ///
  /// In en, this message translates to:
  /// **'Delivery fees'**
  String get breakdownDeliveryFees;

  /// Bonuses
  ///
  /// In en, this message translates to:
  /// **'Bonuses'**
  String get breakdownBonuses;

  /// Deductions
  ///
  /// In en, this message translates to:
  /// **'Deductions'**
  String get breakdownDeductions;

  /// Cash to hand in
  ///
  /// In en, this message translates to:
  /// **'Cash to hand in'**
  String get cashToHandIn;

  /// Cash you took from customers for TastyLife. It is not part of your earnings.
  ///
  /// In en, this message translates to:
  /// **'Cash you took from customers for TastyLife. It is not part of your earnings.'**
  String get cashToHandInNotEarnings;

  /// Show my position
  ///
  /// In en, this message translates to:
  /// **'Show my position'**
  String get centreOnMe;

  /// Customer's note
  ///
  /// In en, this message translates to:
  /// **'Customer\'s note'**
  String get customerNote;

  /// Deliveries
  ///
  /// In en, this message translates to:
  /// **'Deliveries'**
  String get deliveriesLabel;

  /// Delivery
  ///
  /// In en, this message translates to:
  /// **'Delivery'**
  String get deliveryOne;

  /// Refused: {reason}. Send a new photo.
  ///
  /// In en, this message translates to:
  /// **'Refused: {reason}. Send a new photo.'**
  String documentRejectedBecause(String reason);

  /// This document was refused. Send a new, clear photo.
  ///
  /// In en, this message translates to:
  /// **'This document was refused. Send a new, clear photo.'**
  String get documentRejectedNoReason;

  /// Sending…
  ///
  /// In en, this message translates to:
  /// **'Sending…'**
  String get documentSending;

  /// Missing
  ///
  /// In en, this message translates to:
  /// **'Missing'**
  String get documentStateMissing;

  /// Under review
  ///
  /// In en, this message translates to:
  /// **'Under review'**
  String get documentStateReview;

  /// Refused
  ///
  /// In en, this message translates to:
  /// **'Refused'**
  String get documentStateRejected;

  /// Expired
  ///
  /// In en, this message translates to:
  /// **'Expired'**
  String get documentStateExpired;

  /// Expires soon
  ///
  /// In en, this message translates to:
  /// **'Expires soon'**
  String get documentStateExpiresSoon;

  /// For a photo that is accepted
  ///
  /// In en, this message translates to:
  /// **'For a photo that is accepted'**
  String get documentTipsTitle;

  /// The whole document in the frame, all four corners
  ///
  /// In en, this message translates to:
  /// **'The whole document in the frame, all four corners'**
  String get documentTipWhole;

  /// Good light, no glare and no blur
  ///
  /// In en, this message translates to:
  /// **'Good light, no glare and no blur'**
  String get documentTipLight;

  /// Every word and number can be read
  ///
  /// In en, this message translates to:
  /// **'Every word and number can be read'**
  String get documentTipReadable;

  /// Your face straight on, nothing covering it
  ///
  /// In en, this message translates to:
  /// **'Your face straight on, nothing covering it'**
  String get documentTipFace;

  /// No filter, no sunglasses, no hat
  ///
  /// In en, this message translates to:
  /// **'No filter, no sunglasses, no hat'**
  String get documentTipNoFilter;

  /// See what is approved and what is still missing.
  ///
  /// In en, this message translates to:
  /// **'See what is approved and what is still missing.'**
  String get documentsCheckProgress;

  /// Open my documents
  ///
  /// In en, this message translates to:
  /// **'Open my documents'**
  String get documentsOpen;

  /// {approved} of {total} required documents approved
  ///
  /// In en, this message translates to:
  /// **'{approved} of {total} required documents approved'**
  String documentsProgress(int approved, int total);

  /// Earned
  ///
  /// In en, this message translates to:
  /// **'Earned'**
  String get earned;

  /// Earnings by day
  ///
  /// In en, this message translates to:
  /// **'Earnings by day'**
  String get earningsByDay;

  /// Help and support
  ///
  /// In en, this message translates to:
  /// **'Help and support'**
  String get helpAndSupport;

  /// Call TastyLife operations
  ///
  /// In en, this message translates to:
  /// **'Call TastyLife operations'**
  String get helpAndSupportSubtitle;

  /// Operations can help with your account, your pay or your documents. For a problem with a delivery, use Help on the delivery screen.
  ///
  /// In en, this message translates to:
  /// **'Operations can help with your account, your pay or your documents. For a problem with a delivery, use Help on the delivery screen.'**
  String get supportSheetBody;

  /// How you are paid
  ///
  /// In en, this message translates to:
  /// **'How you are paid'**
  String get howYouArePaid;

  /// TastyLife pays what you earn, bonuses and deductions included, with each statement, to this account.
  ///
  /// In en, this message translates to:
  /// **'TastyLife pays what you earn, bonuses and deductions included, with each statement, to this account.'**
  String get payoutScheduleNote;

  /// Choose your language
  ///
  /// In en, this message translates to:
  /// **'Choose your language'**
  String get languageChoose;

  /// Allow your location
  ///
  /// In en, this message translates to:
  /// **'Allow your location'**
  String get locationExplainerTitle;

  /// TastyLife needs to know where you are to send you orders and guide you to them.
  ///
  /// In en, this message translates to:
  /// **'TastyLife needs to know where you are to send you orders and guide you to them.'**
  String get locationExplainerBody;

  /// Get orders from restaurants near you
  ///
  /// In en, this message translates to:
  /// **'Get orders from restaurants near you'**
  String get locationReasonOrders;

  /// Customers see you arrive with their order
  ///
  /// In en, this message translates to:
  /// **'Customers see you arrive with their order'**
  String get locationReasonCustomers;

  /// Your position is shared only while you are online
  ///
  /// In en, this message translates to:
  /// **'Your position is shared only while you are online'**
  String get locationReasonPrivacy;

  /// Looking for orders…
  ///
  /// In en, this message translates to:
  /// **'Looking for orders…'**
  String get lookingForOrders;

  /// You are offline
  ///
  /// In en, this message translates to:
  /// **'You are offline'**
  String get youAreOffline;

  /// Finding your position…
  ///
  /// In en, this message translates to:
  /// **'Finding your position…'**
  String get mapLocating;

  /// Map unavailable
  ///
  /// In en, this message translates to:
  /// **'Map unavailable'**
  String get mapUnavailable;

  /// Orders still arrive, and Navigate opens your maps app.
  ///
  /// In en, this message translates to:
  /// **'Orders still arrive, and Navigate opens your maps app.'**
  String get mapUnavailableBody;

  /// See all
  ///
  /// In en, this message translates to:
  /// **'See all'**
  String get seeEarnings;

  /// Online
  ///
  /// In en, this message translates to:
  /// **'Online'**
  String get statusOnline;

  /// On delivery
  ///
  /// In en, this message translates to:
  /// **'On delivery'**
  String get statusOnDelivery;

  /// Online time
  ///
  /// In en, this message translates to:
  /// **'Online time'**
  String get statOnlineTime;

  /// Accepted
  ///
  /// In en, this message translates to:
  /// **'Accepted'**
  String get statAcceptance;

  /// Rating
  ///
  /// In en, this message translates to:
  /// **'Rating'**
  String get statRating;

  /// {hours} h {minutes} min
  ///
  /// In en, this message translates to:
  /// **'{hours} h {minutes} min'**
  String durationHoursMinutes(int hours, int minutes);

  /// {minutes} min
  ///
  /// In en, this message translates to:
  /// **'{minutes} min'**
  String durationMinutes(int minutes);

  /// No ratings yet
  ///
  /// In en, this message translates to:
  /// **'No ratings yet'**
  String get ratingNone;

  /// {count} ratings
  ///
  /// In en, this message translates to:
  /// **'{count} ratings'**
  String ratingFrom(int count);

  /// {distance} away · about {minutes} min
  ///
  /// In en, this message translates to:
  /// **'{distance} away · about {minutes} min'**
  String offerPickupEta(String distance, int minutes);

  /// About {distance} from the restaurant
  ///
  /// In en, this message translates to:
  /// **'About {distance} from the restaurant'**
  String offerDropDistance(String distance);

  /// Arrive by {time}
  ///
  /// In en, this message translates to:
  /// **'Arrive by {time}'**
  String offerArriveBy(String time);

  /// Message
  ///
  /// In en, this message translates to:
  /// **'Message'**
  String get message;

  /// Send the customer a message
  ///
  /// In en, this message translates to:
  /// **'Send the customer a message'**
  String get messageCustomer;

  /// Send the restaurant a message
  ///
  /// In en, this message translates to:
  /// **'Send the restaurant a message'**
  String get messageRestaurant;

  /// Send a message
  ///
  /// In en, this message translates to:
  /// **'Send a message'**
  String get quickMessagesTitle;

  /// Choose a message. It opens in your messages app, ready to send.
  ///
  /// In en, this message translates to:
  /// **'Choose a message. It opens in your messages app, ready to send.'**
  String get quickMessagesBody;

  /// Hello, I am on my way to collect the order.
  ///
  /// In en, this message translates to:
  /// **'Hello, I am on my way to collect the order.'**
  String get quickMsgOnWayToRestaurant;

  /// Hello, I am at the restaurant for the order.
  ///
  /// In en, this message translates to:
  /// **'Hello, I am at the restaurant for the order.'**
  String get quickMsgAtRestaurant;

  /// Hello, I am on my way with your order.
  ///
  /// In en, this message translates to:
  /// **'Hello, I am on my way with your order.'**
  String get quickMsgOnWayToCustomer;

  /// Hello, I am outside with your order.
  ///
  /// In en, this message translates to:
  /// **'Hello, I am outside with your order.'**
  String get quickMsgOutside;

  /// Hello, I cannot find the address. Can you help me?
  ///
  /// In en, this message translates to:
  /// **'Hello, I cannot find the address. Can you help me?'**
  String get quickMsgCannotFind;

  /// Write my own message
  ///
  /// In en, this message translates to:
  /// **'Write my own message'**
  String get writeOwnMessage;

  /// Could not open messages for {number}.
  ///
  /// In en, this message translates to:
  /// **'Could not open messages for {number}.'**
  String couldNotMessage(String number);

  /// The app is under maintenance
  ///
  /// In en, this message translates to:
  /// **'The app is under maintenance'**
  String get remoteMaintenanceTitle;

  /// Expected back at {time}
  ///
  /// In en, this message translates to:
  /// **'Expected back at {time}'**
  String remoteMaintenanceBack(String time);

  /// Support: {phone}
  ///
  /// In en, this message translates to:
  /// **'Support: {phone}'**
  String remoteSupport(String phone);

  /// This version of the driver app is no longer supported. Install the latest version from the store to keep receiving deliveries.
  ///
  /// In en, this message translates to:
  /// **'This version of the driver app is no longer supported. Install the latest version from the store to keep receiving deliveries.'**
  String get remoteUpdateBody;

  /// A new version of the driver app is available.
  ///
  /// In en, this message translates to:
  /// **'A new version of the driver app is available.'**
  String get remoteUpdateAvailable;

  /// Update
  ///
  /// In en, this message translates to:
  /// **'Update'**
  String get remoteUpdateNow;

  /// Later
  ///
  /// In en, this message translates to:
  /// **'Later'**
  String get remoteUpdateLater;

  /// Privacy choices
  ///
  /// In en, this message translates to:
  /// **'Privacy choices'**
  String get privacyTitle;

  /// Nothing is switched on unless you say so. You can change your mind at any time.
  ///
  /// In en, this message translates to:
  /// **'Nothing is switched on unless you say so. You can change your mind at any time.'**
  String get privacyIntro;

  /// The wording changed. Check this choice again.
  ///
  /// In en, this message translates to:
  /// **'The wording changed. Check this choice again.'**
  String get privacyReview;

  /// Help improve the app
  ///
  /// In en, this message translates to:
  /// **'Help improve the app'**
  String get privacyAnalyticsTitle;

  /// Share how you use the app (screens opened, errors), without your name, so we can fix problems.
  ///
  /// In en, this message translates to:
  /// **'Share how you use the app (screens opened, errors), without your name, so we can fix problems.'**
  String get privacyAnalyticsBody;

  /// Location when you are not working
  ///
  /// In en, this message translates to:
  /// **'Location when you are not working'**
  String get privacyLocationTitle;

  /// Let the app read your position in the background while you are offline, to suggest busy areas. During a delivery your position is always used: it is part of the work.
  ///
  /// In en, this message translates to:
  /// **'Let the app read your position in the background while you are offline, to suggest busy areas. During a delivery your position is always used: it is part of the work.'**
  String get privacyLocationBody;

  /// Offers by notification
  ///
  /// In en, this message translates to:
  /// **'Offers by notification'**
  String get privacyPushTitle;

  /// Bonuses, challenges and news from TastyLife, as notifications.
  ///
  /// In en, this message translates to:
  /// **'Bonuses, challenges and news from TastyLife, as notifications.'**
  String get privacyPushBody;

  /// Offers by SMS
  ///
  /// In en, this message translates to:
  /// **'Offers by SMS'**
  String get privacySmsTitle;

  /// Bonuses and news by text message to your number.
  ///
  /// In en, this message translates to:
  /// **'Bonuses and news by text message to your number.'**
  String get privacySmsBody;

  /// Message
  ///
  /// In en, this message translates to:
  /// **'Message'**
  String get chatMessage;

  /// Write to the customer
  ///
  /// In en, this message translates to:
  /// **'Write to the customer'**
  String get chatWithCustomer;

  /// Messages from the customer: {count} unread
  ///
  /// In en, this message translates to:
  /// **'Messages from the customer: {count} unread'**
  String chatUnreadTooltip(int count);

  /// The customer
  ///
  /// In en, this message translates to:
  /// **'The customer'**
  String get chatTheCustomer;

  /// typing…
  ///
  /// In en, this message translates to:
  /// **'typing…'**
  String get chatTyping;

  /// Messages are not available right now.
  ///
  /// In en, this message translates to:
  /// **'Messages are not available right now.'**
  String get chatUnavailable;

  /// Messages are possible during the delivery and up to 30 minutes after it.
  ///
  /// In en, this message translates to:
  /// **'Messages are possible during the delivery and up to 30 minutes after it.'**
  String get chatClosed;

  /// Write to the customer about the delivery, or tap a ready-made message.
  ///
  /// In en, this message translates to:
  /// **'Write to the customer about the delivery, or tap a ready-made message.'**
  String get chatEmpty;

  /// Write a message
  ///
  /// In en, this message translates to:
  /// **'Write a message'**
  String get chatWrite;

  /// Send
  ///
  /// In en, this message translates to:
  /// **'Send'**
  String get chatSend;

  /// Not sent. Tap to try again.
  ///
  /// In en, this message translates to:
  /// **'Not sent. Tap to try again.'**
  String get chatNotSent;

  /// Sending…
  ///
  /// In en, this message translates to:
  /// **'Sending…'**
  String get chatSending;

  /// Read
  ///
  /// In en, this message translates to:
  /// **'Read'**
  String get chatRead;

  /// Sent
  ///
  /// In en, this message translates to:
  /// **'Sent'**
  String get chatSent;

  /// A phone number or email was hidden.
  ///
  /// In en, this message translates to:
  /// **'A phone number or email was hidden.'**
  String get chatMasked;

  /// Help improve the app?
  ///
  /// In en, this message translates to:
  /// **'Help improve the app?'**
  String get analyticsAskTitle;

  /// Yes, share
  ///
  /// In en, this message translates to:
  /// **'Yes, share'**
  String get analyticsAskYes;

  /// No thanks
  ///
  /// In en, this message translates to:
  /// **'No thanks'**
  String get analyticsAskNo;

  /// You can change this at any time in Privacy choices.
  ///
  /// In en, this message translates to:
  /// **'You can change this at any time in Privacy choices.'**
  String get analyticsAskNote;

  /// Show busy areas
  ///
  /// In en, this message translates to:
  /// **'Show busy areas'**
  String get demandShow;

  /// Hide busy areas
  ///
  /// In en, this message translates to:
  /// **'Hide busy areas'**
  String get demandHide;

  /// Busy areas near you
  ///
  /// In en, this message translates to:
  /// **'Busy areas near you'**
  String get busyAreasTitle;

  /// Busy areas in your city
  ///
  /// In en, this message translates to:
  /// **'Busy areas in your city'**
  String get busyAreasTitleCity;

  /// Looking for busy areas…
  ///
  /// In en, this message translates to:
  /// **'Looking for busy areas…'**
  String get busyAreasLoading;

  /// No busy areas right now. Look again in a few minutes.
  ///
  /// In en, this message translates to:
  /// **'No busy areas right now. Look again in a few minutes.'**
  String get busyAreasNone;

  /// Busy areas could not be loaded. Pull down to try again.
  ///
  /// In en, this message translates to:
  /// **'Busy areas could not be loaded. Pull down to try again.'**
  String get busyAreasFailed;

  /// Very busy
  ///
  /// In en, this message translates to:
  /// **'Very busy'**
  String get busyAreaVeryBusy;

  /// Busy
  ///
  /// In en, this message translates to:
  /// **'Busy'**
  String get busyAreaBusy;

  /// Some orders
  ///
  /// In en, this message translates to:
  /// **'Some orders'**
  String get busyAreaSome;

  /// Busy now
  ///
  /// In en, this message translates to:
  /// **'Busy now'**
  String get busyAreaNow;

  /// Usually busy at this hour
  ///
  /// In en, this message translates to:
  /// **'Usually busy at this hour'**
  String get busyAreaUsually;

  /// {distance} away
  ///
  /// In en, this message translates to:
  /// **'{distance} away'**
  String busyAreaAway(String distance);

  /// Orders waiting for a driver in the city: {count}
  ///
  /// In en, this message translates to:
  /// **'Orders waiting for a driver in the city: {count}'**
  String busyAreasWaiting(int count);

  /// Allow the app to use your location to see the nearest first. Your position stays on your phone for this.
  ///
  /// In en, this message translates to:
  /// **'Allow the app to use your location to see the nearest first. Your position stays on your phone for this.'**
  String get busyAreasLocationNote;

  /// From where orders are collected. Nothing about customers is shown.
  ///
  /// In en, this message translates to:
  /// **'From where orders are collected. Nothing about customers is shown.'**
  String get busyAreasPrivacy;

  /// Hand in cash
  ///
  /// In en, this message translates to:
  /// **'Hand in cash'**
  String get cashHandInTitle;

  /// {held} held of {limit}
  ///
  /// In en, this message translates to:
  /// **'{held} held of {limit}'**
  String cashHeldOfLimit(String held, String limit);

  /// {percent} percent of your cash limit used
  ///
  /// In en, this message translates to:
  /// **'{percent} percent of your cash limit used'**
  String cashUsedPercent(int percent);

  /// Cash orders are paused until you hand cash in. Orders paid by mobile money still come.
  ///
  /// In en, this message translates to:
  /// **'Cash orders are paused until you hand cash in. Orders paid by mobile money still come.'**
  String get cashOrdersPaused;

  /// You are close to your cash limit. Hand cash in soon to keep getting cash orders.
  ///
  /// In en, this message translates to:
  /// **'You are close to your cash limit. Hand cash in soon to keep getting cash orders.'**
  String get cashCloseToLimit;

  /// Hand in {amount} to be back under the warning amount.
  ///
  /// In en, this message translates to:
  /// **'Hand in {amount} to be back under the warning amount.'**
  String cashToHandInAmount(String amount);

  /// Questions? Call {phone}
  ///
  /// In en, this message translates to:
  /// **'Questions? Call {phone}'**
  String cashQuestions(String phone);

  /// Next statement: {date}
  ///
  /// In en, this message translates to:
  /// **'Next statement: {date}'**
  String payoutNextStatement(String date);

  /// For the week of {from} to {to}
  ///
  /// In en, this message translates to:
  /// **'For the week of {from} to {to}'**
  String payoutCoversWeek(String from, String to);

  /// The money is usually sent within {days} days of the statement.
  ///
  /// In en, this message translates to:
  /// **'The money is usually sent within {days} days of the statement.'**
  String payoutWithinDays(int days);

  /// TastyLife sends the money after the statement is made.
  ///
  /// In en, this message translates to:
  /// **'TastyLife sends the money after the statement is made.'**
  String get payoutFollowsStatement;

  /// {amount} on statement {number} is waiting to be paid.
  ///
  /// In en, this message translates to:
  /// **'{amount} on statement {number} is waiting to be paid.'**
  String payoutWaiting(String amount, String number);

  /// Food is ready
  ///
  /// In en, this message translates to:
  /// **'Food is ready'**
  String get foodIsReady;

  /// + {tip} tip · {total} in all
  ///
  /// In en, this message translates to:
  /// **'+ {tip} tip · {total} in all'**
  String offerPayWithTip(String tip, String total);

  /// Collect {amount} in cash first, then ask for the code.
  ///
  /// In en, this message translates to:
  /// **'Collect {amount} in cash first, then ask for the code.'**
  String cashCollectFirst(String amount);

  /// I collected {amount} in cash
  ///
  /// In en, this message translates to:
  /// **'I collected {amount} in cash'**
  String cashCollectedConfirm(String amount);

  /// The driver's booked shift is going on now
  ///
  /// In en, this message translates to:
  /// **'On shift until {time}'**
  String shiftOnNow(String time);

  /// The next shift the driver's fleet booked
  ///
  /// In en, this message translates to:
  /// **'Next shift: {day}, {from} – {to}'**
  String shiftNext(String day, String from, String to);

  /// Day of a shift: today
  ///
  /// In en, this message translates to:
  /// **'today'**
  String get shiftToday;

  /// Day of a shift: tomorrow
  ///
  /// In en, this message translates to:
  /// **'tomorrow'**
  String get shiftTomorrow;

  /// The fleet booked no shift for the driver
  ///
  /// In en, this message translates to:
  /// **'No shift booked'**
  String get shiftNoneBooked;

  /// The fleet requires booked shifts
  ///
  /// In en, this message translates to:
  /// **'{fleet} sends you orders only during your booked shifts.'**
  String shiftOnlyDuring(String fleet);

  /// More shifts booked this week
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 more shift this week} other{{count} more shifts this week}}'**
  String shiftMore(int count);

  /// Title of the pickup-code box on the restaurant card
  ///
  /// In en, this message translates to:
  /// **'Pickup code'**
  String get pickupCodeTitle;

  /// Under the pickup code: the restaurant checks it before handing over the food
  ///
  /// In en, this message translates to:
  /// **'Show it at the counter'**
  String get pickupCodeHint;

  /// Title of the restaurant chat before its name is known
  ///
  /// In en, this message translates to:
  /// **'The restaurant'**
  String get chatTheRestaurant;

  /// Tooltip of the Message button before pickup
  ///
  /// In en, this message translates to:
  /// **'Message the restaurant'**
  String get chatWithRestaurant;

  /// Tooltip of the Call button before pickup: an in-app call
  ///
  /// In en, this message translates to:
  /// **'Call the restaurant in the app'**
  String get callRestaurantInApp;
  /// Shift card: open the swap / day off sheet
  ///
  /// In en, this message translates to:
  /// **'Swap a shift or ask for a day off'**
  String get shiftRequestOpen;

  /// Requests the company has not answered
  ///
  /// In en, this message translates to:
  /// **'{count} request waiting for your company'**
  String shiftRequestsWaiting(String count);

  /// Sheet title
  ///
  /// In en, this message translates to:
  /// **'Swap a shift or ask for a day off'**
  String get shiftRequestTitle;

  /// Who answers
  ///
  /// In en, this message translates to:
  /// **'{fleet} answers in the app's messages.'**
  String shiftRequestIntro(String fleet);

  /// Segment
  ///
  /// In en, this message translates to:
  /// **'Give a shift away'**
  String get shiftRequestSwap;

  /// Segment
  ///
  /// In en, this message translates to:
  /// **'Day off'**
  String get shiftRequestDayOff;

  /// No shift to give away
  ///
  /// In en, this message translates to:
  /// **'No booked shift to give away.'**
  String get shiftRequestNoShifts;

  /// Already asked
  ///
  /// In en, this message translates to:
  /// **'Already asked'**
  String get shiftRequestAlreadyAsked;

  /// Pick a day
  ///
  /// In en, this message translates to:
  /// **'Pick the day'**
  String get shiftRequestPickDay;

  /// Note field
  ///
  /// In en, this message translates to:
  /// **'Why (optional)'**
  String get shiftRequestNote;

  /// Send button
  ///
  /// In en, this message translates to:
  /// **'Send to my company'**
  String get shiftRequestSend;

  /// Sending
  ///
  /// In en, this message translates to:
  /// **'Sending…'**
  String get shiftRequestSending;

  /// Sent
  ///
  /// In en, this message translates to:
  /// **'Sent. Your company will answer in your messages.'**
  String get shiftRequestSent;

  /// Your requests
  ///
  /// In en, this message translates to:
  /// **'Your requests'**
  String get shiftRequestYours;

  /// A swap request
  ///
  /// In en, this message translates to:
  /// **'Give away {date} at {time}'**
  String shiftRequestSwapLine(String date, String time);

  /// A day off request
  ///
  /// In en, this message translates to:
  /// **'Day off {day}'**
  String shiftRequestDayOffLine(String day);

  /// Status
  ///
  /// In en, this message translates to:
  /// **'Waiting for your company'**
  String get shiftRequestPending;

  /// Status
  ///
  /// In en, this message translates to:
  /// **'Approved'**
  String get shiftRequestApproved;

  /// Status
  ///
  /// In en, this message translates to:
  /// **'Declined'**
  String get shiftRequestDeclined;

  /// Status
  ///
  /// In en, this message translates to:
  /// **'Taken back'**
  String get shiftRequestWithdrawn;

  /// Withdraw
  ///
  /// In en, this message translates to:
  /// **'Take back'**
  String get shiftRequestTakeBack;

  /// Inbox title
  ///
  /// In en, this message translates to:
  /// **'Messages'**
  String get inboxTitle;

  /// Empty inbox
  ///
  /// In en, this message translates to:
  /// **'No messages yet. Your company's messages and answers to your requests show here.'**
  String get inboxEmpty;

  /// Unread count
  ///
  /// In en, this message translates to:
  /// **'{count} new'**
  String inboxUnread(String count);

  /// Menu subtitle
  ///
  /// In en, this message translates to:
  /// **'Your delivery company'**
  String get companyYourCompany;

  /// Menu subtitle with phone
  ///
  /// In en, this message translates to:
  /// **'Call {phone}'**
  String companyCall(String phone);

  /// Menu subtitle when paused
  ///
  /// In en, this message translates to:
  /// **'Paused you for now'**
  String get companyPausedShort;

  /// Home banner
  ///
  /// In en, this message translates to:
  /// **'{company} paused you. You get no orders until they resume you.'**
  String companyPaused(String company);

  /// Home banner with reason
  ///
  /// In en, this message translates to:
  /// **'{company} paused you: {reason}. You get no orders until they resume you.'**
  String companyPausedBecause(String company, String reason);

  /// Last hand-in recorded
  ///
  /// In en, this message translates to:
  /// **'Last hand-in recorded: {amount}'**
  String cashLastHandIn(String amount);
}

class _AppLocalizationsDelegate
    extends LocalizationsDelegate<AppLocalizations> {
  const _AppLocalizationsDelegate();

  @override
  Future<AppLocalizations> load(Locale locale) {
    return SynchronousFuture<AppLocalizations>(lookupAppLocalizations(locale));
  }

  @override
  bool isSupported(Locale locale) =>
      <String>['en', 'fr', 'ln', 'lua', 'sw'].contains(locale.languageCode);

  @override
  bool shouldReload(_AppLocalizationsDelegate old) => false;
}

AppLocalizations lookupAppLocalizations(Locale locale) {
  // Lookup logic when only language code is specified.
  switch (locale.languageCode) {
    case 'en':
      return AppLocalizationsEn();
    case 'fr':
      return AppLocalizationsFr();
    case 'ln':
      return AppLocalizationsLn();
    case 'lua':
      return AppLocalizationsLua();
    case 'sw':
      return AppLocalizationsSw();
  }

  throw FlutterError(
    'AppLocalizations.delegate failed to load unsupported locale "$locale". This is likely '
    'an issue with the localizations generation tool. Please file an issue '
    'on GitHub with a reproducible sample app and the gen-l10n configuration '
    'that was used.',
  );
}
