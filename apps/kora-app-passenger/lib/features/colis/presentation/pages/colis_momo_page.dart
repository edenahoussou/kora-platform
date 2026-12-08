import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:go_router/go_router.dart';

import '../../../../core/di/injector.dart';
import '../../../../core/l10n/app_localization.dart';
import '../../../../core/router/app_router.dart';
import '../../../../core/utils/title_color.dart';
import '../../../../core/widgets/screen_header.dart';
import '../../../../core/widgets/section_title.dart';
import '../../../auth/domain/entities/phone_country.dart';
import '../../../auth/presentation/widgets/phone_country_picker.dart';
import '../../../payment/domain/entities/payment_catalog.dart';
import '../../../payment/presentation/pages/mobile_money_page.dart';
import '../../../payment/presentation/widgets/labelled_field.dart';
import '../../../payment/presentation/widgets/operator_badge.dart';
import '../../../payment/presentation/widgets/operator_tile.dart';
import '../../../payment/presentation/widgets/payment_amount_card.dart';
import '../../data/datasources/colis_network_mock.dart';
import '../bloc/colis_draft_cubit.dart';
import '../bloc/colis_payment_cubit.dart';
import 'colis_checkout_args.dart';
import 'colis_missing_checkout.dart';

/// Le règlement d'une expédition par FedaPay : l'opérateur, le numéro,
/// puis l'attente.
///
/// Même écran que pour un billet, et pour la même raison : FedaPay pousse
/// la demande sur le téléphone du payeur, et il lui faut donc le réseau
/// et le numéro **avant** l'appel. KKiaPay, lui, les recueille dans sa
/// propre feuille — c'est [ColisGatewayPage] qui le sert.
///
/// **Le débit est réel** : l'écran appelle le paiement du colis chez le
/// serveur, qui pousse la demande à l'encaisseur. Il n'y a plus rien de
/// simulé ici.
class ColisMomoPage extends StatelessWidget {
  const ColisMomoPage({super.key, this.args});

  /// `null` si l'écran est ouvert sans données (lien profond).
  final ColisCheckoutArgs? args;

  @override
  Widget build(BuildContext context) => BlocProvider(
    create: (_) => getIt<ColisPaymentCubit>(),
    child: _MomoBody(args: args),
  );
}

class _MomoBody extends StatefulWidget {
  const _MomoBody({this.args});

  final ColisCheckoutArgs? args;

  @override
  State<_MomoBody> createState() => _ColisMomoPageState();
}

class _ColisMomoPageState extends State<_MomoBody> {
  final _phone = TextEditingController();

  /// La **marque** retenue (`mtn_momo`, `wave`…), sans suffixe de pays.
  ///
  /// Le réseau exact — celui que l'API attend — ne se résout qu'à
  /// l'appui, en croisant cette marque avec l'indicatif composé : le
  /// même Moov s'appelle `moov_flooz` au Bénin, `moov_flooz_ci` en Côte
  /// d'Ivoire et `moov_flooz_tg` au Togo.
  String? _brand;
  var _country = PhoneCountry.benin;

  @override
  void initState() {
    super.initState();
    // L'encaisseur a pu imposer son réseau : « MTN MoMo » retenu à
    // l'écran précédent ne sert que MTN, et il n'y a rien à choisir.
    _brand = widget.args?.network ?? (_fixed ? _brands.single : null);
  }

  @override
  void dispose() {
    _phone.dispose();
    super.dispose();
  }

  /// Les réseaux que l'encaisseur retenu sait débiter.
  ///
  /// Ils viennent du catalogue du serveur, porté par les arguments. La
  /// liste locale ne sert plus qu'au lien profond, ouvert sans lui.
  List<String> get _networks {
    final served = widget.args?.networks ?? const <String>[];

    return served.isEmpty ? kColisMomoNetworks : served;
  }

  /// Les **marques** servies, une seule fois chacune.
  ///
  /// Le serveur annonce FedaPay sur les neuf réseaux de ses trois pays :
  /// pris tels quels, ils donnaient une grille où « MTN MoMo »
  /// apparaissait deux fois et « Moov Flooz » trois fois, sans rien pour
  /// les distinguer — le payeur tirait au sort. Le pays, lui, vient de
  /// l'indicatif qu'il compose, pas d'une vignette.
  List<String> get _brands => PaymentProvider.brandsIn(_networks);

  /// L'opérateur est décidé d'avance : l'encaisseur n'en sert qu'un.
  bool get _fixed => _brands.length == 1;

  /// Le pays desservi que désigne l'indicatif composé.
  ///
  /// Le catalogue ne connaît que le Bénin, la Côte d'Ivoire et le Togo :
  /// un indicatif hors de ces trois-là ne correspond à aucun réseau, et
  /// l'écran le dit plutôt que d'envoyer une demande que le serveur
  /// refuserait — `ParcelPayments::pay()` rejette en 422 tout réseau
  /// dont le pays diffère de celui du hub de départ.
  String get _countryCode => switch (_country.code) {
    '+229' => 'BJ',
    '+225' => 'CI',
    '+228' => 'TG',
    _ => '',
  };

  /// L'indicatif d'un pays desservi, dans l'autre sens.
  static PhoneCountry? _countryOf(String code) {
    final dialling = switch (code) {
      'BJ' => '+229',
      'CI' => '+225',
      'TG' => '+228',
      _ => null,
    };
    if (dialling == null) return null;

    for (final country in PhoneCountry.all) {
      if (country.code == dialling) return country;
    }
    return null;
  }

  /// Retient une marque, et accorde l'indicatif avec elle.
  ///
  /// Wave et Orange Money sont ivoiriens, T-Money togolais : les choisir
  /// sous l'indicatif béninois ne menait nulle part. L'écran corrige
  /// donc l'indicatif lui-même, et ne laisse le choix au payeur que
  /// lorsque la marque est servie dans plusieurs pays.
  void _chooseBrand(String brand) {
    final served = PaymentProvider.countriesServingIn(_networks, brand);
    final country = served.contains(_countryCode)
        ? null
        : _countryOf(served.firstOrNull ?? '');

    setState(() {
      _brand = brand;
      if (country != null) _country = country;
    });
  }

  /// Lance le règlement, et n'avance que si le serveur l'a accepté.
  ///
  /// C'est le premier appel du parcours qui engage de l'argent. Le
  /// montant est celui que le serveur a arrêté sur la pesée — l'app le
  /// renvoie, elle ne le recompose pas — et la clé d'idempotence du
  /// brouillon fait qu'un double appui ne peut pas ouvrir deux
  /// encaissements.
  Future<void> _pay(ColisCheckoutArgs args) async {
    final drafts = context.read<ColisDraftCubit>();
    final parcelUuid = drafts.state.parcelUuid;
    final brand = _brand;
    if (parcelUuid == null || brand == null) return;

    // Le réseau exact se croise ici : la marque choisie plus le pays de
    // l'indicatif composé. Envoyer `moov_flooz` avec un numéro ivoirien
    // ferait débiter un compte dans le mauvais pays — le serveur déduit
    // le pays du réseau, pas du numéro, et refuse l'écart en 422.
    final network = PaymentProvider.networkIn(_networks, brand, _countryCode);
    if (network == null) {
      KoraToaster.show(
        context,
        context.l10n.paymentMomoNetworkCountry(
          mobileMoneyLabel(brand),
          _country.name,
        ),
      );

      return;
    }

    final phone = '${_country.code} ${_phone.text.trim()}';
    final payments = context.read<ColisPaymentCubit>();

    // Une clé par tentative, comme sur l'écran de la feuille : le
    // serveur ne consomme la clé qu'une fois, et la reprendre après un
    // échec faisait refuser la tentative suivante — l'écran restait
    // immobile, sans que personne ait appuyé deux fois. On ne la garde
    // que si un paiement est encore en vol.
    final key = payments.state.isPending
        ? drafts.rememberPaymentKey()
        : drafts.renewPaymentKey();

    final attempt = await payments.pay(
      parcelUuid: parcelUuid,
      method: 'mobile_money',
      amount: args.due,
      idempotencyKey: key,
      provider: args.gatewayId,
      network: network,
      payerPhone: phone,
      walletAmount: args.walletApplied == 0 ? null : args.walletApplied,
    );

    if (!mounted) return;

    if (attempt == null) {
      KoraToaster.show(
        context,
        payments.state.message ?? context.l10n.colisPaymentFailed,
      );

      return;
    }

    drafts.rememberPayment(attempt.id);
    unawaited(
      context.push(
        AppRouter.colisPendingPath,
        extra: args.withPayer(
          network: network,
          payerLabel: mobileMoneyLabel(network),
          payerPhone: phone,
          startedAt: DateTime.now(),
        ),
      ),
    );
  }

  /// Le numéro tient quand il a le compte de chiffres du pays composé.
  bool get _phoneIsValid {
    final digits = _phone.text.replaceAll(RegExp(r'\D'), '');
    return digits.length == _country.digits;
  }

  bool get _canPay => _brand != null && _phoneIsValid;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final args = widget.args;
    final sending = context.watch<ColisPaymentCubit>().state.isBusy;

    if (args == null) return const ColisMissingCheckout();

    return Scaffold(
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 18),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              ScreenHeader(
                eyebrow: l10n.colisCheckoutEyebrow,
                title: l10n.paymentMomoTitle,
              ),
              Expanded(
                child: ListView(
                  padding: EdgeInsets.zero,
                  children: [
                    // Le montant d'abord, comme sur un terminal de
                    // paiement : c'est ce qu'on vérifie avant de choisir
                    // par où l'on paie.
                    PaymentAmountCard(total: l10n.colisAmount(args.due)),
                    const SizedBox(height: AppSpacing.md),
                    // Rien à choisir quand l'encaisseur ne sert qu'un
                    // réseau : on le nomme, et on passe au numéro. La
                    // grille des trois opérateurs reposait la question
                    // qu'on venait de trancher en touchant « MTN MoMo »,
                    // et laissait même désigner un réseau que cet
                    // encaisseur-là ne débite pas.
                    if (_fixed)
                      _FixedOperator(network: _brands.single)
                    else ...[
                      SectionTitle(title: l10n.paymentMomoOperator),
                      // Deux par ligne : en colonne, les trois opérateurs
                      // repoussaient le champ du numéro sous le pli.
                      for (var row = 0; row < _brands.length; row += 2)
                        Padding(
                          padding: const EdgeInsets.only(bottom: AppSpacing.sm),
                          // `IntrinsicHeight` donne aux deux vignettes la
                          // hauteur de la plus haute : « Celtiis Cash »
                          // tient sur deux lignes là où « MTN » n'en prend
                          // qu'une.
                          child: IntrinsicHeight(
                            child: Row(
                              crossAxisAlignment: CrossAxisAlignment.stretch,
                              children: [
                                for (var col = row; col < row + 2; col++)
                                  Expanded(
                                    // La ligne impaire garde sa moitié
                                    // vide : sans elle, le dernier
                                    // opérateur s'étirerait sur toute la
                                    // largeur et ne ressemblerait plus
                                    // aux autres.
                                    child: col < _brands.length
                                        ? Padding(
                                            padding: EdgeInsets.only(
                                              left: col == row
                                                  ? 0
                                                  : AppSpacing.sm / 2,
                                              right: col == row
                                                  ? AppSpacing.sm / 2
                                                  : 0,
                                            ),
                                            child: OperatorTile(
                                              network: _brands[col],
                                              selected: _brand == _brands[col],
                                              onTap: () =>
                                                  _chooseBrand(_brands[col]),
                                            ),
                                          )
                                        : const SizedBox.shrink(),
                                  ),
                              ],
                            ),
                          ),
                        ),
                    ],
                    const SizedBox(height: AppSpacing.sm),
                    LabelledField(
                      label: l10n.paymentMomoPhone,
                      child: Row(
                        children: [
                          // Même paire indicatif + numéro que l'écran
                          // des destinataires : on débite parfois un
                          // compte togolais depuis le Bénin.
                          PhoneCountryButton(
                            country: _country,
                            onCountry: (country) =>
                                setState(() => _country = country),
                          ),
                          const SizedBox(width: AppSpacing.sm),
                          Expanded(
                            child: KoraInput(
                              hint: _country.example,
                              controller: _phone,
                              keyboardType: TextInputType.phone,
                              onChanged: (_) => setState(() {}),
                            ),
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(height: AppSpacing.md),
                    // Le rappel qui protège le payeur : personne ne doit
                    // lui demander son code secret.
                    KoraAlert(
                      icon: Icons.shield_outlined,
                      title: l10n.paymentMomoNoticeTitle,
                      message: l10n.paymentMomoNotice,
                      variant: KoraAlertVariant.info,
                    ),
                    const SizedBox(height: AppSpacing.sm),
                    // La mention « démonstration » a disparu : la
                    // demande part vraiment chez l'encaisseur, et
                    // promettre le contraire serait faux.
                    // Le bouton d'assistance flotte au-dessus de cette
                    // liste : sans cet espace, il couvrirait le dernier
                    // élément une fois la liste arrivée en bout.
                    const SizedBox(height: 104),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.only(bottom: AppSpacing.lg),
                child: KoraButton(
                  label: l10n.colisPayCta(args.due),
                  icon: Icons.arrow_forward_rounded,
                  iconPosition: KoraButtonIconPosition.edges,
                  // Inerte tant que la saisie ne tient pas : un bouton
                  // qui refuse après coup fait recommencer pour rien.
                  onPressed: _canPay && !sending
                      ? () => unawaited(_pay(args))
                      : null,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// L'opérateur que l'encaisseur impose, posé comme un fait.
///
/// Toucher « MTN MoMo » à l'écran des moyens **est** le choix de
/// l'opérateur. La vignette ne se coche donc pas : elle rappelle ce qui
/// a été retenu, et le payeur n'a plus que son numéro à donner.
class _FixedOperator extends StatelessWidget {
  const _FixedOperator({required this.network});

  final String network;

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;

    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: koraColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.md),
        border: Border.all(color: koraColors.line),
      ),
      child: Row(
        children: [
          OperatorBadge(network: network),
          const SizedBox(width: 11),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(
                  context.l10n.colisMomoOperatorFixed.toUpperCase(),
                  style: AppTextStyles.eyebrow(koraColors.textMuted),
                ),
                const SizedBox(height: 3),
                Text(
                  mobileMoneyLabel(network),
                  style: AppTextStyles.titleMedium(context.koraTitleColor),
                ),
              ],
            ),
          ),
          const SizedBox(width: 8),
          const Icon(
            Icons.check_circle_rounded,
            size: 20,
            color: AppColors.gold,
          ),
        ],
      ),
    );
  }
}
