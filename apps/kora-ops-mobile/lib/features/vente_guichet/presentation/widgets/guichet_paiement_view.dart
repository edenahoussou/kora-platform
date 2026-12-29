import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:go_router/go_router.dart';

import '../../../../app/router/app_routes.dart';

import '../../../../core/widgets/sale_summary.dart';
import '../../domain/entities/guichet_catalog.dart';
import '../../domain/entities/guichet_payment.dart';
import '../../domain/entities/guichet_traveller.dart';
import '../cubit/guichet_sale_cubit.dart';
import 'guichet_comptoir_section.dart';
import 'guichet_error_note.dart';

/// Étape paiement de la vente guichet, sur le modèle des écrans de
/// paiement de l'app passager :
///
/// - le **montant** d'abord, sur la carte bleu nuit « Paiement sécurisé » ;
/// - le rappel de la **tenue des places** ;
/// - la **passerelle** (MTN MoMo, FedaPay…) avec son logo ;
/// - l'**opérateur** du payeur, en vignettes deux par ligne ;
/// - le **numéro à débiter** et le rappel de sécurité doré ;
/// - « **Payer 8 000 XOF** » en bas d'écran.
///
/// Une fois la demande partie, l'écran devient celui de l'attente :
/// « Paiement en cours de vérification… », vérifié automatiquement, avec
/// « Actualiser le statut » si cela traîne.
///
/// Les moyens viennent du serveur (`payments/methods`). Avec la caisse du
/// convoyeur (`AppConfig.guichetCaisse`), l'encaissement se fait au
/// comptoir à la place : espèces ou Mobile Money sur un compte de l'agence
/// ([GuichetComptoirSection]).
class GuichetPaiementView extends StatefulWidget {
  const GuichetPaiementView({super.key});

  @override
  State<GuichetPaiementView> createState() => _GuichetPaiementViewState();
}

class _GuichetPaiementViewState extends State<GuichetPaiementView> {
  final TextEditingController _phone = TextEditingController();
  GuichetPaymentOption? _option;
  String? _network;
  bool _showErrors = false;

  /// Au comptoir : le paiement saisi, `null` tant qu'il est incomplet.
  CounterPayment? _counterPayment;

  @override
  void initState() {
    super.initState();
    final GuichetSaleState state = context.read<GuichetSaleCubit>().state;
    // Le payeur est d'ordinaire le premier voyageur.
    if (state.travellers.isNotEmpty) _phone.text = state.travellers.first.phone;
    if (state.paymentOptions.length == 1) _choose(state.paymentOptions.first);
  }

  @override
  void dispose() {
    _phone.dispose();
    super.dispose();
  }

  void _choose(GuichetPaymentOption option) {
    final List<String> brands = _brandsOf(option);
    setState(() {
      _option = option;
      _network = brands.length == 1 ? brands.first : null;
    });
  }

  String? get _phoneError {
    final int digits = _phone.text.replaceAll(RegExp(r'\D'), '').length;
    if (digits == 0) return 'Saisissez le numéro à débiter.';
    if (digits < 8) return 'Ce numéro est trop court.';

    return null;
  }

  String? get _networkError {
    final GuichetPaymentOption? option = _option;
    if (option == null || !option.needsNetwork) return null;
    if (_brandsOf(option).length > 1 && _network == null) {
      return 'Choisissez l’opérateur du payeur.';
    }

    return null;
  }

  void _submit(GuichetSaleCubit cubit) {
    final GuichetPaymentOption? option = _option;
    if (option == null) return;
    if (_phoneError != null || _networkError != null) {
      setState(() => _showErrors = true);
      return;
    }
    cubit.pay(
      option: option,
      phone: _phone.text.trim(),
      network: _networkCode(option, _network),
    );
  }

  @override
  Widget build(BuildContext context) {
    final GuichetSaleCubit cubit = context.read<GuichetSaleCubit>();
    final GuichetSaleState state = context.watch<GuichetSaleCubit>().state;
    final GuichetBooking? booking = state.booking;
    final String total = booking == null
        ? '—'
        : guichetMoney(booking.totalAmount, booking.currency);

    final GuichetPayment? payment = state.payment;
    if (payment != null && payment.isPending) {
      return _PendingView(
        payment: payment,
        busy: state.isBusy,
        onRefresh: cubit.checkPayment,
      );
    }

    final bool busy = state.isBusy;
    final GuichetPaymentOption? option = _option;
    final List<String> brands = option == null
        ? const <String>[]
        : _brandsOf(option);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        if (state.errorMessage != null)
          GuichetErrorNote(message: state.errorMessage!),
        Expanded(
          child: ListView(
            padding: EdgeInsets.zero,
            children: <Widget>[
              if (booking?.expiresAt != null) ...<Widget>[
                _HoldReminder(until: booking!.expiresAt!),
                const SizedBox(height: 11),
              ],
              // Le récapitulatif de l'app passager : le voyage, les
              // voyageurs (« Modifier » ramène à la saisie), le prix.
              if (state.departure case final GuichetDeparture departure)
                SaleTripCard(
                  tagLabel: departure.comfortLabel,
                  // Sur un aller-retour, la réservation porte les sièges
                  // des deux sens : chaque carte montre les siens.
                  seatCodes: !state.isRoundTrip && booking != null
                      ? booking.seatCodes
                      : state.travellers
                            .map((GuichetTraveller t) => t.seatCode)
                            .toList(),
                  // La ville, pas l'adresse complète de l'arrêt : le gros
                  // « ville → ville » du récap reste lisible, comme la carte
                  // de départ (`GuichetDepartsView`). Donner l'arrêt entier
                  // (« Cotonou · Saint Michel, Rue… ») débordait et mangeait
                  // toute la carte.
                  origin: _city(departure.originName),
                  destination: _city(departure.destinationName),
                  whenLabel: saleWhenLabel(departure.departsAt),
                  boardingLabel: state.isRoundTrip ? 'Aller' : 'Vente guichet',
                ),
              if (state.isRoundTrip)
                if (state.returnDeparture
                    case final GuichetDeparture returnDeparture) ...<Widget>[
                  const SizedBox(height: 11),
                  SaleTripCard(
                    tagLabel: returnDeparture.comfortLabel,
                    seatCodes: state.returnSeatCodes,
                    origin: _city(returnDeparture.originName),
                    destination: _city(returnDeparture.destinationName),
                    whenLabel: saleWhenLabel(returnDeparture.departsAt),
                    boardingLabel: 'Retour',
                  ),
                ],
              SaleSectionTitle(
                title: state.travellers.length > 1 ? 'Voyageurs' : 'Voyageur',
                actionLabel: 'Modifier',
                onAction: busy ? null : cubit.back,
              ),
              SalePassengersCard(
                passengers: <SalePassenger>[
                  for (final GuichetTraveller t in state.travellers)
                    SalePassenger(
                      name: t.fullName,
                      phone: t.phone,
                      seatCode: t.seatCode,
                    ),
                ],
              ),
              const SaleSectionTitle(title: 'Détail du prix'),
              if (booking != null)
                SalePriceCard(
                  ticketsLabel: _ticketsLabel(
                    state.travellers.length,
                    state.departure?.comfortLabel,
                    roundTrip: state.isRoundTrip,
                  ),
                  subtotal: guichetMoney(
                    booking.subtotalAmount,
                    booking.currency,
                  ),
                  unitPrice: state.travellers.length > 1
                      ? guichetMoney(
                          booking.subtotalAmount ~/ state.travellers.length,
                          booking.currency,
                        )
                      : null,
                  // Calculées par le serveur au devis : la remise groupe
                  // tombe d'office dès que le seuil de voyageurs réglé par
                  // l'exploitation est atteint.
                  discounts: <SalePriceDiscount>[
                    if (booking.promotionDiscountAmount > 0)
                      SalePriceDiscount(
                        label: 'Code promo',
                        amount: guichetMoney(
                          booking.promotionDiscountAmount,
                          booking.currency,
                        ),
                      ),
                    if (booking.groupDiscountAmount > 0)
                      SalePriceDiscount(
                        label:
                            'Remise groupe (${state.travellers.length} '
                            'voyageurs)',
                        amount: guichetMoney(
                          booking.groupDiscountAmount,
                          booking.currency,
                        ),
                      ),
                  ],
                  reference: booking.reference,
                  total: total,
                ),
              const SizedBox(height: AppSpacing.md),
              if (state.counterMode)
                if (!state.counterCaisseOpen)
                  _Notice(
                    message: busy
                        ? 'Lecture de votre caisse…'
                        : 'Votre caisse n’est pas ouverte pour aujourd’hui. '
                              'Ouvrez-la, puis revenez encaisser : les places '
                              'restent retenues jusqu’à l’heure indiquée.',
                    actionLabel: 'Ouvrir ma caisse',
                    onRetry: busy
                        ? null
                        : () async {
                            await context.push(AppRoutes.caisse);
                            await cubit.loadPaymentOptions();
                          },
                  )
                else if (booking != null)
                  GuichetComptoirSection(
                    totalAmount: booking.totalAmount,
                    currency: booking.currency,
                    accounts: state.counterAccounts,
                    enabled: !busy,
                    payerName: state.travellers.isEmpty
                        ? ''
                        : state.travellers.first.fullName,
                    payerPhone: state.travellers.isEmpty
                        ? ''
                        : state.travellers.first.phone,
                    onChanged: (CounterPayment? p) =>
                        setState(() => _counterPayment = p),
                  )
                else
                  const SizedBox.shrink()
              else if (state.paymentOptions.isEmpty)
                _Notice(
                  message: busy
                      ? 'Chargement des moyens de paiement…'
                      : 'Aucun paiement Mobile Money n’est disponible pour '
                            'le moment.',
                  onRetry: busy ? null : cubit.loadPaymentOptions,
                )
              else ...<Widget>[
                const _SectionTitle('Comment le voyageur paie-t-il ?'),
                for (final GuichetPaymentOption o
                    in state.paymentOptions) ...<Widget>[
                  _GatewayTile(
                    option: o,
                    selected: o == option,
                    onTap: busy ? null : () => _choose(o),
                  ),
                  const SizedBox(height: 10),
                ],
                Text(
                  'Espèces : pas encore acceptées par le serveur pour la '
                  'vente guichet.',
                  style: AppTextStyles.caption(context.koraColors.textMuted),
                ),
                if (option != null && brands.length > 1) ...<Widget>[
                  const SizedBox(height: AppSpacing.lg),
                  const _SectionTitle('Choisissez l’opérateur'),
                  _OperatorGrid(
                    brands: brands,
                    selected: _network,
                    onTap: busy
                        ? null
                        : (String brand) => setState(() => _network = brand),
                  ),
                  if (_showErrors && _networkError != null)
                    Text(
                      _networkError!,
                      style: AppTextStyles.caption(AppColors.danger),
                    ),
                ],
                if (option != null) ...<Widget>[
                  const SizedBox(height: AppSpacing.md),
                  _LabelledField(
                    label: 'Numéro à débiter',
                    error: _showErrors || _phone.text.isNotEmpty
                        ? _phoneError
                        : null,
                    child: KoraInput(
                      hint: '+229 01 97 00 00 00',
                      controller: _phone,
                      keyboardType: TextInputType.phone,
                      prefixIcon: Icons.smartphone_rounded,
                      enabled: !busy,
                      invalid:
                          (_showErrors || _phone.text.isNotEmpty) &&
                          _phoneError != null,
                      onChanged: (_) => setState(() {}),
                    ),
                  ),
                  const SizedBox(height: AppSpacing.md),
                  const _SecurityNotice(),
                ],
              ],
              const SizedBox(height: AppSpacing.lg),
            ],
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        if (state.counterMode)
          KoraButton(
            label: 'Encaisser $total',
            isLoading: busy,
            onPressed:
                _counterPayment == null ||
                    busy ||
                    booking == null ||
                    !state.counterCaisseOpen
                ? null
                : () => cubit.payAtCounter(_counterPayment!),
          )
        else
          KoraButton(
            label: 'Payer $total',
            isLoading: busy,
            onPressed: option == null || busy || booking == null
                ? null
                : () => _submit(cubit),
          ),
      ],
    );
  }
}

/// « 2 billets Standard ».
String _ticketsLabel(int count, String? comfort, {bool roundTrip = false}) {
  final String base = count > 1 ? '$count billets' : '1 billet';
  final String trip = roundTrip ? '$base aller-retour' : base;

  return comfort == null || roundTrip ? trip : '$trip $comfort';
}

/// Montant avec séparateur de milliers : `8 000 XOF`.
String guichetMoney(int amount, String currency) {
  final String s = amount.toString();
  final StringBuffer out = StringBuffer();
  for (int i = 0; i < s.length; i++) {
    if (i > 0 && (s.length - i) % 3 == 0) out.write(' ');
    out.write(s[i]);
  }

  return '$out $currency';
}

/// La ville d'un libellé d'arrêt (« Cotonou · Saint Michel, Rue… » →
/// « Cotonou ») : on ne garde que la partie avant le « · ». Sans séparateur,
/// le libellé est rendu tel quel. Même règle que `GuichetDepartsView`.
String _city(String stopName) => stopName.split(' · ').first;

/// Les marques d'opérateur d'une passerelle, chacune une fois : le serveur
/// suffixe le pays (`moov_flooz_tg`), le payeur reconnaît sa marque.
List<String> _brandsOf(GuichetPaymentOption option) {
  final List<String> brands = <String>[];
  for (final GuichetNetwork network in option.networks) {
    final String brand = _brandOf(network.code);
    if (!brands.contains(brand)) brands.add(brand);
  }

  return brands;
}

String _brandOf(String code) {
  for (final String suffix in const <String>['_bj', '_ci', '_tg']) {
    if (code.endsWith(suffix)) {
      return code.substring(0, code.length - suffix.length);
    }
  }

  return code;
}

/// Le code réseau à envoyer pour une marque : celui que le serveur a
/// annoncé, suffixe de pays compris.
String? _networkCode(GuichetPaymentOption option, String? brand) {
  if (brand == null) return null;
  for (final GuichetNetwork network in option.networks) {
    if (_brandOf(network.code) == brand) return network.code;
  }

  return brand;
}

const Map<String, String> _brandLabels = <String, String>{
  'mtn_momo': 'MTN MoMo',
  'moov_flooz': 'Moov Flooz',
  'celtiis_cash': 'Celtiis Cash',
  'wave': 'Wave',
  'orange_money': 'Orange Money',
  'tmoney': 'T-Money',
};

String _brandLabel(String brand) =>
    _brandLabels[brand] ??
    brand
        .split('_')
        .where((String w) => w.isNotEmpty)
        .map((String w) => w[0].toUpperCase() + w.substring(1))
        .join(' ');

String? _gatewayLogo(String provider) => switch (provider) {
  'kkiapay' => 'assets/images/payment/kkiapay.png',
  'fedapay' => 'assets/images/payment/fedapay.jpg',
  'mtn_momo' => 'assets/images/payment/momo_mark.png',
  _ => null,
};

class _SectionTitle extends StatelessWidget {
  const _SectionTitle(this.title);

  final String title;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.sm),
      child: Text(
        title,
        style: AppTextStyles.titleMedium(
          context.koraColors.textPrimary,
        ).copyWith(fontWeight: FontWeight.w800),
      ),
    );
  }
}

/// « Places retenues jusqu'à 12:15 » : la protection a une fin, le
/// convoyeur doit la voir avant de faire patienter le voyageur.
/// Le chrono du guichet web (`useHoldCountdown`) : le temps qui reste
/// avant que le serveur relâche les places, mis à jour chaque seconde,
/// avec une barre qui se vide. Il passe au rouge dans les 5 dernières
/// minutes, puis annonce l'expiration.
class _HoldReminder extends StatefulWidget {
  const _HoldReminder({required this.until});

  final DateTime until;

  /// Durée d'un blocage quand le début n'est pas connu (même valeur que
  /// le guichet web) : elle sert seulement à remplir la barre.
  static const Duration holdDuration = Duration(minutes: 15);
  static const Duration urgency = Duration(minutes: 5);

  @override
  State<_HoldReminder> createState() => _HoldReminderState();
}

class _HoldReminderState extends State<_HoldReminder> {
  Timer? _ticker;
  late Duration _total = _computeTotal();

  Duration _remaining() {
    final Duration left = widget.until.difference(DateTime.now());
    return left.isNegative ? Duration.zero : left;
  }

  Duration _computeTotal() {
    final Duration left = _remaining();
    return left > _HoldReminder.holdDuration
        ? left
        : _HoldReminder.holdDuration;
  }

  @override
  void initState() {
    super.initState();
    _start();
  }

  void _start() {
    _ticker?.cancel();
    _ticker = Timer.periodic(const Duration(seconds: 1), (Timer timer) {
      if (!mounted) return;
      setState(() {});
      // Expirée : plus rien ne bouge, le chrono s'arrête.
      if (_remaining() == Duration.zero) timer.cancel();
    });
  }

  @override
  void didUpdateWidget(_HoldReminder oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.until != widget.until) {
      _total = _computeTotal();
      if (_ticker?.isActive != true) _start();
    }
  }

  @override
  void dispose() {
    _ticker?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final Duration left = _remaining();
    final bool expired = left == Duration.zero;
    final bool urgent = !expired && left <= _HoldReminder.urgency;
    final Color accent = expired || urgent
        ? AppColors.danger
        : koraColors.textPrimary;
    final String clock =
        '${left.inMinutes}:'
        '${(left.inSeconds % 60).toString().padLeft(2, '0')}';
    final DateTime local = widget.until.toLocal();
    final String hhmm =
        '${local.hour.toString().padLeft(2, '0')}:'
        '${local.minute.toString().padLeft(2, '0')}';

    return KoraCard(
      variant: KoraCardVariant.mist,
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: <Widget>[
          Row(
            children: <Widget>[
              Icon(Icons.timer_outlined, size: 18, color: accent),
              const SizedBox(width: AppSpacing.sm),
              Expanded(
                child: Text(
                  expired
                      ? 'Réservation expirée : les places sont relâchées.'
                      : 'Places retenues jusqu’à $hhmm',
                  style: AppTextStyles.body(
                    expired ? AppColors.danger : koraColors.textPrimary,
                  ).copyWith(fontWeight: FontWeight.w700),
                ),
              ),
              if (!expired)
                Text(
                  clock,
                  style: TextStyle(
                    color: urgent ? AppColors.danger : AppColors.gold,
                    fontSize: 18,
                    fontWeight: FontWeight.w900,
                    fontFeatures: const <FontFeature>[
                      FontFeature.tabularFigures(),
                    ],
                  ),
                ),
            ],
          ),
          const SizedBox(height: AppSpacing.sm),
          ClipRRect(
            borderRadius: BorderRadius.circular(AppRadius.pill),
            child: LinearProgressIndicator(
              value: (left.inMilliseconds / _total.inMilliseconds).clamp(
                0.0,
                1.0,
              ),
              minHeight: 5,
              backgroundColor: koraColors.line,
              color: urgent || expired ? AppColors.danger : AppColors.gold,
            ),
          ),
          if (urgent) ...<Widget>[
            const SizedBox(height: 6),
            Text(
              'Encaissez maintenant : la réservation expire bientôt.',
              style: AppTextStyles.caption(AppColors.danger),
            ),
          ],
        ],
      ),
    );
  }
}

/// Une passerelle : son logo, son nom, « Mobile Money », et le liseré
/// doré quand c'est elle qui encaissera.
class _GatewayTile extends StatelessWidget {
  const _GatewayTile({
    required this.option,
    required this.selected,
    required this.onTap,
  });

  final GuichetPaymentOption option;
  final bool selected;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final String? logo = _gatewayLogo(option.provider);

    Widget badge;
    if (logo != null && option.provider == 'mtn_momo') {
      badge = ClipRRect(
        borderRadius: BorderRadius.circular(AppRadius.input),
        child: Image.asset(logo, width: 52, height: 52, fit: BoxFit.cover),
      );
    } else if (logo != null) {
      badge = Container(
        width: 52,
        height: 52,
        decoration: BoxDecoration(
          color: AppColors.white,
          borderRadius: BorderRadius.circular(AppRadius.input),
          border: Border.all(color: koraColors.line),
        ),
        clipBehavior: Clip.antiAlias,
        padding: const EdgeInsets.all(4),
        child: Image.asset(logo, fit: BoxFit.contain),
      );
    } else {
      badge = Container(
        width: 52,
        height: 52,
        alignment: Alignment.center,
        decoration: BoxDecoration(
          color: AppColors.gold,
          borderRadius: BorderRadius.circular(AppRadius.input),
        ),
        child: const Icon(
          Icons.smartphone_rounded,
          size: 26,
          color: AppColors.kora,
        ),
      );
    }

    return Semantics(
      button: true,
      selected: selected,
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        child: Container(
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            color: selected
                ? AppColors.gold.withValues(alpha: 0.12)
                : koraColors.surface,
            borderRadius: BorderRadius.circular(AppRadius.lg),
            border: Border.all(
              color: selected ? AppColors.gold : koraColors.line,
              width: selected ? 2 : 1,
            ),
          ),
          child: Row(
            children: <Widget>[
              badge,
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisSize: MainAxisSize.min,
                  children: <Widget>[
                    Text(
                      option.label,
                      style: AppTextStyles.titleMedium(koraColors.textPrimary),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      'Mobile Money · validé sur le téléphone du payeur',
                      style: AppTextStyles.body(koraColors.textMuted),
                    ),
                  ],
                ),
              ),
              Icon(
                selected
                    ? Icons.check_circle_rounded
                    : Icons.radio_button_unchecked_rounded,
                color: selected ? AppColors.gold : koraColors.textMuted,
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Les opérateurs, deux par ligne, comme dans l'app passager.
class _OperatorGrid extends StatelessWidget {
  const _OperatorGrid({
    required this.brands,
    required this.selected,
    required this.onTap,
  });

  final List<String> brands;
  final String? selected;
  final ValueChanged<String>? onTap;

  @override
  Widget build(BuildContext context) {
    return Column(
      children: <Widget>[
        for (int row = 0; row < brands.length; row += 2)
          Padding(
            padding: const EdgeInsets.only(bottom: AppSpacing.sm),
            child: IntrinsicHeight(
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: <Widget>[
                  for (int col = row; col < row + 2; col++)
                    Expanded(
                      child: col < brands.length
                          ? Padding(
                              padding: EdgeInsets.only(
                                left: col == row ? 0 : AppSpacing.sm / 2,
                                right: col == row ? AppSpacing.sm / 2 : 0,
                              ),
                              child: _OperatorTile(
                                brand: brands[col],
                                selected: selected == brands[col],
                                onTap: onTap == null
                                    ? null
                                    : () => onTap!(brands[col]),
                              ),
                            )
                          : const SizedBox.shrink(),
                    ),
                ],
              ),
            ),
          ),
      ],
    );
  }
}

class _OperatorTile extends StatelessWidget {
  const _OperatorTile({
    required this.brand,
    required this.selected,
    required this.onTap,
  });

  static const Set<String> _logos = <String>{
    'mtn_momo',
    'moov_flooz',
    'celtiis_cash',
    'wave',
    'orange_money',
    'tmoney',
  };

  final String brand;
  final bool selected;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final String label = _brandLabel(brand);

    Widget badge;
    if (brand == 'mtn_momo') {
      badge = ClipRRect(
        borderRadius: BorderRadius.circular(AppRadius.sm),
        child: Image.asset(
          'assets/images/operators/mtn_momo.png',
          width: 46,
          height: 46,
          fit: BoxFit.cover,
        ),
      );
    } else if (_logos.contains(brand)) {
      badge = Container(
        width: 46,
        height: 46,
        padding: const EdgeInsets.all(3),
        decoration: BoxDecoration(
          color: AppColors.white,
          borderRadius: BorderRadius.circular(AppRadius.sm),
          border: Border.all(color: koraColors.line),
        ),
        clipBehavior: Clip.antiAlias,
        child: Image.asset(
          'assets/images/operators/$brand.png',
          fit: BoxFit.contain,
        ),
      );
    } else {
      badge = Container(
        width: 46,
        height: 46,
        alignment: Alignment.center,
        decoration: BoxDecoration(
          color: koraColors.line,
          borderRadius: BorderRadius.circular(AppRadius.sm),
        ),
        child: Text(
          label.isEmpty ? '?' : label.substring(0, 2).toUpperCase(),
          style: TextStyle(
            color: koraColors.textPrimary,
            fontSize: 13,
            fontWeight: FontWeight.w900,
          ),
        ),
      );
    }

    return Semantics(
      button: true,
      selected: selected,
      label: label,
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(AppRadius.md),
        child: Container(
          padding: const EdgeInsets.symmetric(
            horizontal: AppSpacing.sm,
            vertical: 10,
          ),
          decoration: BoxDecoration(
            color: selected
                ? AppColors.gold.withValues(alpha: 0.12)
                : koraColors.surface,
            borderRadius: BorderRadius.circular(AppRadius.md),
            border: Border.all(
              color: selected ? AppColors.gold : koraColors.line,
              width: selected ? 2 : 1,
            ),
          ),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: <Widget>[
              badge,
              const SizedBox(height: 6),
              Text(
                label,
                textAlign: TextAlign.center,
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: AppTextStyles.titleMedium(koraColors.textPrimary),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _LabelledField extends StatelessWidget {
  const _LabelledField({required this.label, required this.child, this.error});

  final String label;
  final Widget child;
  final String? error;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        Text(
          label,
          style: TextStyle(
            color: koraColors.textPrimary,
            fontSize: 13,
            fontWeight: FontWeight.w800,
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        child,
        if (error != null) ...<Widget>[
          const SizedBox(height: 6),
          Text(error!, style: AppTextStyles.caption(AppColors.danger)),
        ],
      ],
    );
  }
}

/// « Avant de valider » : personne ne doit demander au voyageur son code
/// secret Mobile Money, pas même le convoyeur.
class _SecurityNotice extends StatelessWidget {
  const _SecurityNotice();

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: AppColors.gold.withValues(alpha: 0.12),
        borderRadius: BorderRadius.circular(AppRadius.input),
        border: Border.all(color: AppColors.gold.withValues(alpha: 0.45)),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: <Widget>[
          Container(
            width: 34,
            height: 34,
            alignment: Alignment.center,
            decoration: const BoxDecoration(
              color: AppColors.gold,
              shape: BoxShape.circle,
            ),
            child: const Icon(
              Icons.shield_rounded,
              size: 18,
              color: AppColors.kora,
            ),
          ),
          const SizedBox(width: 9),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: <Widget>[
                Text(
                  'AVANT DE VALIDER',
                  style: AppTextStyles.eyebrow(koraColors.textMuted),
                ),
                const SizedBox(height: 3),
                Text(
                  'Une demande de confirmation apparaîtra sur le téléphone '
                  'du payeur. Il compose lui-même son code secret : ne le '
                  'lui demandez jamais.',
                  style: TextStyle(
                    color: koraColors.textPrimary,
                    fontSize: 12,
                    height: 1.4,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _Notice extends StatelessWidget {
  const _Notice({
    required this.message,
    this.onRetry,
    this.actionLabel = 'Réessayer',
  });

  final String message;
  final VoidCallback? onRetry;
  final String actionLabel;

  @override
  Widget build(BuildContext context) {
    return KoraCard(
      variant: KoraCardVariant.mist,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: <Widget>[
          Text(
            message,
            style: AppTextStyles.body(context.koraColors.textMuted),
          ),
          if (onRetry != null) ...<Widget>[
            const SizedBox(height: AppSpacing.md),
            KoraButton(
              label: actionLabel,
              variant: KoraButtonVariant.ghost,
              onPressed: onRetry,
            ),
          ],
        ],
      ),
    );
  }
}

/// L'attente de la validation, comme l'écran « Paiement en cours de
/// vérification… » de l'app passager. Le cubit relit le paiement tout
/// seul ; « Actualiser le statut » apparaît si cela traîne.
class _PendingView extends StatefulWidget {
  const _PendingView({
    required this.payment,
    required this.busy,
    required this.onRefresh,
  });

  final GuichetPayment payment;
  final bool busy;
  final VoidCallback onRefresh;

  @override
  State<_PendingView> createState() => _PendingViewState();
}

class _PendingViewState extends State<_PendingView> {
  static const Duration _lateAfter = Duration(seconds: 45);

  Timer? _timer;
  bool _isLate = false;

  @override
  void initState() {
    super.initState();
    _timer = Timer(_lateAfter, () {
      if (mounted) setState(() => _isLate = true);
    });
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final int seconds = widget.payment.pollingIntervalSeconds ?? 10;

    return ListView(
      children: <Widget>[
        const SizedBox(height: AppSpacing.xl),
        Center(
          child: Container(
            width: 72,
            height: 72,
            alignment: Alignment.center,
            decoration: BoxDecoration(
              color: AppColors.gold.withValues(alpha: 0.18),
              shape: BoxShape.circle,
            ),
            child: Icon(
              Icons.autorenew_rounded,
              size: 34,
              color: koraColors.textPrimary,
            ),
          ),
        ),
        const SizedBox(height: AppSpacing.lg),
        Text(
          'Paiement en cours de vérification…',
          textAlign: TextAlign.center,
          style: AppTextStyles.heading2(koraColors.textPrimary),
        ),
        const SizedBox(height: AppSpacing.sm),
        Text(
          _isLate
              ? 'Le paiement met plus de temps que prévu. Demandez au payeur '
                    'de vérifier la fenêtre de son opérateur, puis actualisez '
                    'le statut.'
              : 'Une demande a été envoyée sur le téléphone du payeur : il '
                    'compose son code secret Mobile Money dans la fenêtre de '
                    'son opérateur. Les places restent retenues pendant ce '
                    'temps.',
          textAlign: TextAlign.center,
          style: AppTextStyles.body(koraColors.textMuted),
        ),
        const SizedBox(height: AppSpacing.lg),
        const Center(child: KoraLoadingIndicator()),
        const SizedBox(height: AppSpacing.md),
        Text(
          'Vérification automatique toutes les $seconds secondes',
          textAlign: TextAlign.center,
          style: AppTextStyles.caption(koraColors.textMuted),
        ),
        const SizedBox(height: AppSpacing.lg),
        if (_isLate)
          KoraButton(
            label: 'Actualiser le statut',
            isLoading: widget.busy,
            onPressed: widget.busy ? null : widget.onRefresh,
          )
        else
          KoraButton(
            label: 'Actualiser le statut',
            variant: KoraButtonVariant.ghost,
            isLoading: widget.busy,
            onPressed: widget.busy ? null : widget.onRefresh,
          ),
        const SizedBox(height: AppSpacing.xl),
      ],
    );
  }
}
