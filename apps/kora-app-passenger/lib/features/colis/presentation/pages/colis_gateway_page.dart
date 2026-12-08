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
import '../../../auth/presentation/bloc/auth_bloc.dart';
import '../../../payment/domain/entities/kkiapay_widget.dart';
import '../../../payment/domain/entities/payment_attempt.dart';
import '../../../payment/domain/entities/payment_catalog.dart';
import '../../../payment/presentation/widgets/kkiapay_checkout.dart';
import '../../../payment/presentation/widgets/operator_badge.dart';
import '../../../payment/presentation/widgets/payment_amount_card.dart';
import '../../data/datasources/colis_network_mock.dart';
import '../bloc/colis_draft_cubit.dart';
import '../bloc/colis_payment_cubit.dart';
import 'colis_checkout_args.dart';
import 'colis_missing_checkout.dart';

/// Le règlement d'une expédition par la feuille de l'encaisseur, carte
/// ou Mobile Money.
///
/// **Rien n'est saisi ici, et c'est volontaire** — comme pour un billet.
/// KKiaPay recueille lui-même le numéro de carte **ou** l'opérateur et le
/// numéro Mobile Money, chez le prestataire : faire transiter un numéro
/// de carte par nos écrans y ferait entrer les obligations PCI-DSS.
/// L'écran se réduit donc à ce qu'il doit dire — le montant, qui
/// encaisse, et un bouton qui ouvre la feuille.
///
/// L'autre passerelle, FedaPay, pousse au contraire la demande sur le
/// téléphone du payeur : il lui faut l'opérateur et le numéro avant
/// l'appel, et c'est [ColisMomoPage] qui les demande.
class ColisGatewayPage extends StatelessWidget {
  const ColisGatewayPage({super.key, required this.isCard, this.args});

  /// Ce que la feuille encaissera. Porté par la route plutôt que par les
  /// arguments : c'est le chemin emprunté qui le fixe, et un lien
  /// profond sans arguments doit quand même savoir de quel écran il
  /// s'agit.
  final bool isCard;

  /// `null` si l'écran est ouvert sans données (lien profond).
  final ColisCheckoutArgs? args;

  @override
  Widget build(BuildContext context) => BlocProvider(
    create: (_) => getIt<ColisPaymentCubit>(),
    child: _GatewayBody(isCard: isCard, args: args),
  );

  /// L'encaisseur de la carte bancaire : la carte est un moyen, pas une
  /// marque, et c'est KKiaPay qui ouvre sa fenêtre.
  static String get _cardGatewayName =>
      colisGatewayOf(ColisGateway.kkiapay).name;
}

class _GatewayBody extends StatefulWidget {
  const _GatewayBody({required this.isCard, this.args});

  final bool isCard;
  final ColisCheckoutArgs? args;

  @override
  State<_GatewayBody> createState() => _GatewayBodyState();
}

class _GatewayBodyState extends State<_GatewayBody> {
  /// La feuille de l'encaisseur est ouverte : elle mène le jeu jusqu'à
  /// son issue, et rien ne doit se poser par-dessus.
  var _sheetOpen = false;

  /// Lance le règlement, puis ouvre la feuille de l'encaisseur.
  ///
  /// **C'est ce que cet écran ne faisait pas.** Le bouton poussait
  /// directement vers l'écran d'attente sans rien demander au serveur :
  /// aucun paiement n'existait, l'attente n'avait donc rien à relire,
  /// et le voyageur restait sur un écran qui tournait sans fin — ni
  /// payé, ni refusé, ni sorti.
  Future<void> _pay(ColisCheckoutArgs args) async {
    final drafts = context.read<ColisDraftCubit>();
    final parcelUuid = drafts.state.parcelUuid;
    if (parcelUuid == null) return;

    final payments = context.read<ColisPaymentCubit>();

    // Une clé par tentative. Elle protège le temps d'une demande — un
    // appel rejoué n'ouvre pas deux encaissements —, mais le serveur ne
    // la consomme qu'une fois : après un échec, la reprendre faisait
    // refuser la tentative suivante sans que personne n'ait appuyé deux
    // fois. On ne la garde donc que si un paiement est encore en vol.
    final key = payments.state.isPending
        ? drafts.rememberPaymentKey()
        : drafts.renewPaymentKey();

    final attempt = await payments.pay(
      parcelUuid: parcelUuid,
      method: widget.isCard ? 'card' : 'mobile_money',
      amount: args.due,
      idempotencyKey: key,
      provider: args.gatewayId,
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

    // L'identifiant du paiement vit dans le brouillon : sans lui,
    // l'écran d'attente ne sait pas quoi relire.
    drafts.rememberPayment(attempt.id);

    if (attempt.needsWidget) {
      await _collect(attempt, args);

      return;
    }

    // Pas de fenêtre à ouvrir : le serveur a pris la main, l'attente
    // interroge jusqu'à l'issue.
    _openPending(args);
  }

  /// Ouvre la feuille KKiaPay, limitée au moyen déjà choisi.
  ///
  /// Lui laisser les deux portes ramènerait le payeur à ce qu'il vient
  /// d'écarter un écran plus tôt.
  Future<void> _collect(PaymentAttempt attempt, ColisCheckoutArgs args) async {
    if (_sheetOpen) return;

    final payments = context.read<ColisPaymentCubit>();
    final drafts = context.read<ColisDraftCubit>();
    final user = context.read<AuthBloc>().state.session?.user;
    final sheet = attempt.widget!;

    _sheetOpen = true;

    try {
      final result = await openKkiapayCheckout(
        context,
        widget: widget.isCard
            ? sheet.restrictedToCard()
            : sheet.restrictedToMomo(),
        name: user?.name,
        email: user?.email,
      );

      if (!mounted) return;

      switch (result.outcome) {
        case KkiapayOutcome.succeeded:
          // Le payeur est allé au bout : **cela ne vaut pas paiement**.
          // On rend l'identifiant de transaction au serveur, qui
          // interroge KKiaPay et conclut lui-même.
          final parcelUuid = drafts.state.parcelUuid;
          if (parcelUuid != null) {
            unawaited(
              payments.verify(
                parcelUuid: parcelUuid,
                paymentUuid: attempt.id,
                transactionId: result.transactionId,
              ),
            );
          }
          _openPending(args);
        case KkiapayOutcome.cancelled:
          // Fermée sans payer : il n'y a rien à dire que le payeur ne
          // sache déjà, et l'écran reste ouvert pour réessayer.
          break;
        case KkiapayOutcome.failed:
          KoraToaster.show(context, context.l10n.paymentWidgetFailed);
      }
    } finally {
      _sheetOpen = false;
    }
  }

  void _openPending(ColisCheckoutArgs args) => unawaited(
    context.push(
      AppRouter.colisPendingPath,
      extra: args.withPayer(
        payerLabel: widget.isCard
            ? ColisGatewayPage._cardGatewayName
            : args.gateway.name,
        startedAt: DateTime.now(),
      ),
    ),
  );

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final args = widget.args;
    final isCard = widget.isCard;

    if (args == null) return const ColisMissingCheckout();

    final sending = context.watch<ColisPaymentCubit>().state.isBusy;
    final gateway = args.gateway;
    // La carte bancaire n'a pas de marque à elle : c'est KKiaPay qui
    // l'encaisse, et c'est son nom qu'il faut annoncer avant que sa
    // fenêtre s'ouvre — sans quoi le payeur la croit étrangère.
    final payer = isCard ? ColisGatewayPage._cardGatewayName : gateway.name;

    return Scaffold(
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 18),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              ScreenHeader(
                eyebrow: l10n.colisCheckoutEyebrow,
                title: isCard ? l10n.paymentCardTitle : l10n.paymentMomoTitle,
              ),
              Expanded(
                child: ListView(
                  padding: EdgeInsets.zero,
                  children: [
                    PaymentAmountCard(total: l10n.colisAmount(args.due)),
                    const SizedBox(height: AppSpacing.md),
                    KoraCard(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Text(
                            l10n.colisGatewaySheetLead(payer),
                            style: AppTextStyles.titleMedium(
                              context.koraTitleColor,
                            ),
                          ),
                          const SizedBox(height: 6),
                          Text(
                            isCard
                                ? l10n.paymentCardLead
                                : l10n.paymentGatewayMomoLead(payer),
                            style: AppTextStyles.body(koraColors.textMuted),
                          ),
                          // Les opérateurs servis, en vignettes : on
                          // reconnaît son réseau avant d'avoir lu la
                          // ligne. Ceux de l'encaisseur, tels que le
                          // serveur les annonce — la liste locale
                          // promettait les trois réseaux béninois à une
                          // passerelle qui n'en sert peut-être pas
                          // autant dans ce pays-là.
                          //
                          // Par **marque** : le serveur suffixe ses
                          // réseaux par pays, et la rangée alignait
                          // sinon le même logo deux ou trois fois.
                          if (!isCard) ...[
                            const SizedBox(height: 10),
                            Row(
                              children: [
                                for (final network in PaymentProvider.brandsIn(
                                  args.networks.isEmpty
                                      ? kColisMomoNetworks
                                      : args.networks,
                                ))
                                  Padding(
                                    padding: const EdgeInsets.only(right: 6),
                                    child: OperatorBadge(
                                      network: network,
                                      size: 30,
                                    ),
                                  ),
                              ],
                            ),
                          ],
                        ],
                      ),
                    ),
                    const SizedBox(height: AppSpacing.md),
                    // Le rappel qui protège le payeur — et seulement sur
                    // le chemin Mobile Money, où il y a un code secret à
                    // ne pas donner. Sur celui de la carte, il répétait
                    // mot pour mot la phrase du pavé au-dessus, et
                    // parlait d'un numéro de carte là où le Mobile Money
                    // n'en demande aucun.
                    if (!isCard) ...[
                      // La card d'information du design system, comme
                      // sur l'écran Mobile Money direct : c'est un
                      // rappel, pas une alerte. Le pavé doré plein
                      // criait plus fort que le bouton qui paie.
                      KoraAlert(
                        icon: Icons.shield_outlined,
                        title: l10n.paymentMomoNoticeTitle,
                        message: l10n.paymentMomoNotice,
                        variant: KoraAlertVariant.info,
                      ),
                      const SizedBox(height: AppSpacing.sm),
                    ],
                    // La mention « démonstration » a disparu : la
                    // demande part vraiment chez l'encaisseur, et
                    // promettre le contraire serait faux.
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
                  // Pendant l'appel, le bouton montre qu'il travaille :
                  // sans cela, l'écran restait immobile et invitait à
                  // appuyer une seconde fois.
                  isLoading: sending,
                  onPressed: sending ? null : () => unawaited(_pay(args)),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
