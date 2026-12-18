import 'package:customer/api/api_error.dart';
import 'package:customer/api/app_config.dart';
import 'package:customer/api/result.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/checkout/checkout_controller.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/features/wallet/send_money_screen.dart';
import 'package:customer/features/wallet/top_up_screen.dart';
import 'package:customer/features/wallet/wallet_models.dart';
import 'package:customer/features/wallet/wallet_receipt_screen.dart';
import 'package:customer/features/wallet/wallet_repository.dart';
import 'package:customer/features/wallet/wallet_screen.dart';
import 'package:customer/screens/customer/account_profile_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

/// A wallet the tests control (docs/ops/wallet.md).
class FakeWalletRepository implements WalletRepository {
  WalletSummary wallet = const WalletSummary(
    enabled: true,
    balanceCentimes: 1500000,
    currency: 'CDF',
    canTopUp: true,
    canSend: true,
    canPay: true,
    mobileMoneyTopUp: true,
    topUpMinCentimes: 100000,
    topUpMaxCentimes: 50000000,
    transferMinCentimes: 50000,
    transferMaxCentimes: 20000000,
  );

  final List<String> calls = [];
  final List<String?> historyKinds = [];
  ApiFailure? nextFailure;
  int statusChecks = 0;

  @override
  Future<Result<WalletSummary>> summary() async {
    calls.add('summary');
    return Success(wallet);
  }

  @override
  Future<Result<Paged<WalletLine>>> history({String? kind, int page = 1}) async {
    historyKinds.add(kind);
    final all = [
      const WalletLine(id: 't-1', kind: 'topup', amountCentimes: 1000000, balanceAfterCentimes: 1000000, currency: 'CDF', method: 'mpesa'),
      const WalletLine(id: 't-2', kind: 'received', amountCentimes: 500000, balanceAfterCentimes: 1500000, currency: 'CDF', otherPerson: 'Bob K.', note: 'Merci'),
    ];
    final items = kind == null ? all : all.where((l) => l.kind == kind).toList();
    return Success(Paged(items: items, page: 1, perPage: 20, total: items.length));
  }

  @override
  Future<Result<TopUpStatus>> topUpMobileMoney({required int amountCentimes, required String method, required String phone, required String idempotencyKey}) async {
    calls.add('topUp:$method:$amountCentimes:$phone');
    return Success(TopUpStatus(status: 'processing', paymentId: 'p-1', amountCentimes: amountCentimes));
  }

  @override
  Future<Result<TopUpStatus>> topUpCard({required int amountCentimes, required String cardId, required String idempotencyKey}) async =>
      Success(TopUpStatus(status: 'succeeded', paymentId: '', amountCentimes: amountCentimes, credited: true));

  @override
  Future<Result<TopUpStatus>> topUpStatus(String paymentId) async {
    statusChecks++;
    return Success(TopUpStatus(status: 'succeeded', paymentId: paymentId, amountCentimes: 500000, credited: true, balanceCentimes: 2000000));
  }

  @override
  Future<Result<WalletRecipient>> recipient(String phone) async => const Success(WalletRecipient(name: 'Bob K.', phone: '+243 ••• ••• 002'));

  @override
  Future<Result<PreparedTransfer>> prepareTransfer({required String phone, required int amountCentimes, String? note, required String idempotencyKey}) async {
    calls.add('prepare:$phone:$amountCentimes:$note');
    final failure = nextFailure;
    if (failure != null) {
      nextFailure = null;
      return Failure(failure);
    }
    return Success(PreparedTransfer(
      transfer: WalletTransfer(id: 'tr-1', status: 'awaiting_confirmation', amountCentimes: amountCentimes, currency: 'CDF', note: note),
      recipient: const WalletRecipient(name: 'Bob K.', phone: '+243 ••• ••• 002'),
      codeSentTo: '+243 ••• ••• 001',
      simulatedCode: '123456',
    ));
  }

  @override
  Future<Result<WalletTransfer>> confirmTransfer({required String transferId, required String code, required String idempotencyKey}) async {
    calls.add('confirm:$transferId:$code');
    return const Success(WalletTransfer(id: 'tr-1', status: 'completed', amountCentimes: 250000, currency: 'CDF'));
  }

  @override
  Future<Result<WalletTransfer>> cancelTransfer(String transferId) async {
    calls.add('cancel:$transferId');
    return const Success(WalletTransfer(id: 'tr-1', status: 'cancelled', amountCentimes: 250000, currency: 'CDF'));
  }

  @override
  Future<Result<String>> startCardSetup() async => const Success('');

  @override
  Future<Result<bool>> removeCard(String cardId) async => const Success(true);
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late FakeBackend backend;
  late FakeWalletRepository repository;

  setUp(() {
    backend = FakeBackend();
    repository = FakeWalletRepository();
  });

  tearDown(() {
    teardownFakeBackend();
    CartController.instance.clear();
  });

  /// The fake backend's services, with the wallet added.
  void installWallet(CustomerSession session) {
    CustomerServices.install(CustomerServices(
      config: const AppConfig(apiBaseUrl: 'https://fake.test/api/v1', showSimulatedOtp: true, developmentTools: true),
      session: session,
      walletRepository: repository,
    ));
  }

  Future<void> pumpScreen(WidgetTester tester, Widget screen) async {
    await tester.binding.setSurfaceSize(const Size(390, 1600));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: screen));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 300));
  }

  group('the Wallet page', () {
    testWidgets('shows the balance, Top up, Send and the history with filters', (tester) async {
      final session = await signedInSession(backend);
      installWallet(session);

      await pumpScreen(tester, const WalletScreen());

      expect(find.byKey(const Key('wallet-balance')), findsOneWidget);
      expect(find.text('15 000 FC'), findsOneWidget);
      expect(find.byKey(const Key('wallet-top-up')), findsOneWidget);
      expect(find.byKey(const Key('wallet-send')), findsOneWidget);
      expect(find.text('Received from Bob K.'), findsOneWidget);
      expect(find.text('Top-up'), findsOneWidget);

      await tester.ensureVisible(find.byKey(const Key('wallet-filter-received')));
      await tester.tap(find.byKey(const Key('wallet-filter-received')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 300));

      expect(repository.historyKinds.last, 'received');
      expect(find.text('Top-up'), findsNothing);
      expect(find.text('Received from Bob K.'), findsOneWidget);
    });

    testWidgets('the balance can be hidden and shown again', (tester) async {
      final session = await signedInSession(backend);
      installWallet(session);

      await pumpScreen(tester, const WalletScreen());
      expect(find.text('15 000 FC'), findsOneWidget);

      await tester.tap(find.byKey(const Key('wallet-hide-balance')));
      await tester.pump();
      expect(find.text('15 000 FC'), findsNothing);

      await tester.tap(find.byKey(const Key('wallet-hide-balance')));
      await tester.pump();
      expect(find.text('15 000 FC'), findsOneWidget);
    });

    testWidgets('says the wallet is not available, and offers nothing, while it is off', (tester) async {
      repository.wallet = WalletSummary.off;
      final session = await signedInSession(backend);
      installWallet(session);

      await pumpScreen(tester, const WalletScreen());

      expect(find.byKey(const Key('wallet-unavailable')), findsOneWidget);
      expect(find.byKey(const Key('wallet-top-up')), findsNothing);
      expect(find.byKey(const Key('wallet-send')), findsNothing);
    });

    testWidgets('hides Send when transfers are off', (tester) async {
      repository.wallet = const WalletSummary(enabled: true, balanceCentimes: 100000, currency: 'CDF', canTopUp: true, mobileMoneyTopUp: true);
      final session = await signedInSession(backend);
      installWallet(session);

      await pumpScreen(tester, const WalletScreen());

      expect(find.byKey(const Key('wallet-top-up')), findsOneWidget);
      expect(find.byKey(const Key('wallet-send')), findsNothing);
    });
  });

  group('the Wallet row on Profile', () {
    testWidgets('is shown with the balance to a signed-in customer while the wallet is on', (tester) async {
      final session = await signedInSession(backend);
      installWallet(session);
      await CustomerServices.instance.wallet!.refresh();

      await pumpScreen(tester, const AccountProfileScreen());

      expect(find.byKey(const Key('account-wallet')), findsOneWidget);
      expect(find.text('15 000 FC'), findsOneWidget);
    });

    testWidgets('is hidden while the wallet is off', (tester) async {
      repository.wallet = WalletSummary.off;
      final session = await signedInSession(backend);
      installWallet(session);
      await CustomerServices.instance.wallet!.refresh();

      await pumpScreen(tester, const AccountProfileScreen());

      expect(find.byKey(const Key('account-wallet')), findsNothing);
    });

    testWidgets('is hidden for a signed-out visitor', (tester) async {
      final session = installFakeBackend(backend);
      installWallet(session);

      await pumpScreen(tester, const AccountProfileScreen());

      expect(find.byKey(const Key('account-wallet')), findsNothing);
      expect(CustomerServices.instance.wallet!.isVisible, isFalse);
    });
  });

  group('sending money', () {
    testWidgets('phone, amount and note, then who it is and the code, then done', (tester) async {
      final session = await signedInSession(backend);
      installWallet(session);
      final wallet = CustomerServices.instance.wallet!;
      await wallet.refresh();

      await pumpScreen(tester, SendMoneyScreen(controller: wallet));

      await tester.enterText(find.byKey(const Key('send-phone')), '0850000002');
      await tester.enterText(find.byKey(const Key('send-amount')), '2500');
      await tester.enterText(find.byKey(const Key('send-note')), 'Pour le repas');
      await tester.tap(find.byKey(const Key('send-continue')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 300));

      expect(repository.calls, contains('prepare:0850000002:250000:Pour le repas'));
      expect(find.text('Send 2 500 FC to Bob K.?'), findsOneWidget);
      expect(find.text('+243 ••• ••• 002'), findsOneWidget);
      // Nothing is sent before the code.
      expect(repository.calls.where((c) => c.startsWith('confirm')), isEmpty);

      await tester.tap(find.byKey(const Key('send-confirm')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 300));

      expect(repository.calls, contains('confirm:tr-1:123456'));
      expect(find.byKey(const Key('send-success')), findsOneWidget);
      expect(find.text('2 500 FC sent to Bob K.'), findsOneWidget);
    });

    testWidgets('a limit is explained in plain words', (tester) async {
      final session = await signedInSession(backend);
      installWallet(session);
      final wallet = CustomerServices.instance.wallet!;
      await wallet.refresh();
      repository.nextFailure = const ApiFailure(
        code: ApiErrorCode.walletLimitReached,
        message: 'This goes over a wallet limit.',
        details: {'limit': 'daily_max', 'left_centimes': 100000},
      );

      await pumpScreen(tester, SendMoneyScreen(controller: wallet));
      await tester.enterText(find.byKey(const Key('send-phone')), '0850000002');
      await tester.enterText(find.byKey(const Key('send-amount')), '5000');
      await tester.tap(find.byKey(const Key('send-continue')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 300));

      expect(find.text('You can send 1 000 FC more today.'), findsOneWidget);
    });

    testWidgets('more than the balance is stopped before asking the server', (tester) async {
      final session = await signedInSession(backend);
      installWallet(session);
      final wallet = CustomerServices.instance.wallet!;
      await wallet.refresh();

      await pumpScreen(tester, SendMoneyScreen(controller: wallet));
      await tester.enterText(find.byKey(const Key('send-phone')), '0850000002');
      await tester.enterText(find.byKey(const Key('send-amount')), '999999');
      await tester.tap(find.byKey(const Key('send-continue')));
      await tester.pump();

      expect(find.text('There is not enough money in your wallet.'), findsOneWidget);
      expect(repository.calls.where((c) => c.startsWith('prepare')), isEmpty);
    });
  });

  group('a receipt', () {
    testWidgets('an order paid from the wallet shows the amount, the order and the reference', (tester) async {
      await pumpScreen(
        tester,
        WalletReceiptScreen(
          line: const WalletLine(
            id: 'wtx-1',
            kind: 'payment',
            amountCentimes: -1850000,
            balanceAfterCentimes: 8450000,
            currency: 'CDF',
            orderReference: 'TL-48213',
            restaurantName: 'Burger Lab',
          ),
          title: 'Order at Burger Lab',
          mark: 'BL',
          markColors: (const Color(0xFFFFF1E2), const Color(0xFF895100)),
        ),
      );

      expect(find.byKey(const Key('receipt-title')), findsOneWidget);
      expect(find.text('TL-48213'), findsOneWidget);
      expect(find.text('wtx-1'), findsOneWidget);
      expect(find.byKey(const Key('receipt-done')), findsOneWidget);
    });
  });

  group('topping up', () {
    testWidgets('an amount chip and a network, then the wallet waits for the network to confirm', (tester) async {
      final session = await signedInSession(backend);
      installWallet(session);
      final wallet = CustomerServices.instance.wallet!;
      await wallet.refresh();

      await tester.binding.setSurfaceSize(const Size(390, 1600));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(MaterialApp(
        theme: TastyTheme.lightTheme,
        home: Builder(
          builder: (context) => Scaffold(
            body: Center(
              child: TextButton(
                onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(
                  builder: (_) => TopUpScreen(controller: wallet, pollEvery: const Duration(milliseconds: 50)),
                )),
                child: const Text('open'),
              ),
            ),
          ),
        ),
      ));
      await tester.tap(find.text('open'));
      await tester.pumpAndSettle();

      await tester.tap(find.byKey(const Key('top-up-chip-500000')));
      await tester.pump();
      await tester.tap(find.byKey(const Key('top-up-orange_money')));
      await tester.pump();
      await tester.enterText(find.byKey(const Key('top-up-phone')), '0850000001');
      await tester.tap(find.byKey(const Key('top-up-submit')));
      await tester.pump();

      expect(repository.calls, contains('topUp:orange_money:500000:0850000001'));
      expect(find.byKey(const Key('top-up-waiting')), findsOneWidget);
      // Nothing is credited before the network confirms.
      expect(wallet.balance, 1500000);

      await tester.pump(const Duration(milliseconds: 60));
      await tester.pump();
      await tester.pumpAndSettle();

      expect(repository.statusChecks, greaterThanOrEqualTo(1));
      expect(wallet.balance, 2000000);
      expect(find.byType(TopUpScreen), findsNothing);
    });
  });

  group('paying with the wallet at checkout', () {
    void addBurger() {
      CartController.instance.clear();
      CartController.instance.setRestaurant(id: 'r-burger', name: 'Burger Lab', branchId: 'branch-burger', assetKey: 'burger-lab');
      CartController.instance.add(CartItem(
        id: FakeBackend.burger.id,
        menuItemId: FakeBackend.burger.id,
        name: FakeBackend.burger.name,
        price: FakeBackend.burger.priceCentimes / 100,
        image: '',
      ));
    }

    test('the whole order from the wallet: sent with the order, nothing left to pay', () async {
      final session = await signedInSession(backend);
      addBurger();
      final checkout = CheckoutController(session: session);
      addTearDown(checkout.dispose);
      await checkout.prepare();
      final payable = checkout.payableCentimes!;

      checkout.setWallet(offered: true, balanceCentimes: payable + 100000);
      expect(checkout.walletOffered, isTrue);
      expect(checkout.walletCentimes, 0, reason: 'Off until the customer turns it on.');

      checkout.toggleWallet(true);
      expect(checkout.walletCentimes, payable);
      expect(checkout.walletCoversAll, isTrue);

      expect(await checkout.place(), isTrue);
      expect(backend.lastWalletCentimes, payable);
      expect(checkout.order!.leftToPay, 0);
      expect(checkout.needsPayment, isFalse);
    });

    test('part from the wallet leaves the rest to pay', () async {
      final session = await signedInSession(backend);
      addBurger();
      final checkout = CheckoutController(session: session);
      addTearDown(checkout.dispose);
      await checkout.prepare();
      final payable = checkout.payableCentimes!;

      checkout.setWallet(offered: true, balanceCentimes: 100000);
      checkout.toggleWallet(true);

      expect(checkout.walletCentimes, 100000);
      expect(checkout.leftToPayCentimes, payable - 100000);
      expect(await checkout.place(), isTrue);
      expect(backend.lastWalletCentimes, 100000);
      expect(checkout.order!.leftToPay, payable - 100000);
    });

    test('an empty or switched-off wallet is not offered', () async {
      final session = await signedInSession(backend);
      addBurger();
      final checkout = CheckoutController(session: session);
      addTearDown(checkout.dispose);
      await checkout.prepare();

      checkout.setWallet(offered: true, balanceCentimes: 0);
      expect(checkout.walletOffered, isFalse);
      checkout.setWallet(offered: false, balanceCentimes: 500000);
      checkout.toggleWallet(true);
      expect(checkout.useWallet, isFalse);
      expect(checkout.walletCentimes, 0);
    });
  });

  test('an order reads the wallet part and what is left to pay', () {
    final order = CustomerOrder.fromJson(const {
      'id': 'o-1',
      'reference': 'TL-1',
      'status': 'placed',
      'total_centimes': 1000000,
      'amount_due_centimes': 1000000,
      'wallet_paid_centimes': 300000,
      'left_to_pay_centimes': 700000,
    });

    expect(order.walletPaidCentimes, 300000);
    expect(order.leftToPay, 700000);
    expect(order.amountDue, 1000000);
  });
}
