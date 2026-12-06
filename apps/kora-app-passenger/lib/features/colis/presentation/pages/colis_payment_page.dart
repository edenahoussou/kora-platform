import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:go_router/go_router.dart';

import '../../../../core/di/injector.dart';
import '../../../../core/l10n/app_localization.dart';
import '../../../../core/router/app_router.dart';
import '../../../../core/utils/title_color.dart';
import '../../../../core/widgets/brand_mini.dart';
import '../../../../core/widgets/screen_header.dart';
import '../../../payment/domain/entities/payment_catalog.dart';
import '../../../payment/presentation/widgets/payment_method_tile.dart';
import '../../data/datasources/colis_network_mock.dart';
import '../bloc/colis_draft_cubit.dart';
import '../bloc/colis_payment_cubit.dart';
import '../widgets/colis_banner.dart';
import '../widgets/colis_surface.dart';
import 'colis_checkout_args.dart';

/// Écran 08 — « Paiement de l'expédition ».
///
/// **Aucun paiement réel n'est déclenché** : le ticket l'interdit et
/// aucun endpoint n'existe. L'écran compose le montant, laisse choisir
/// entre le solde KORA et un encaisseur, puis passe à la confirmation.
///
/// Le Wallet se déduit avant l'encaisseur : c'est de l'argent déjà chez
/// KORA, et le faire payer deux fois serait un comble.
///
/// La maquette fait de ce choix une liste à cocher, suivie d'un bouton
/// qui emmène vers l'écran de l'encaisseur retenu — et non d'une suite
/// de cartes qui s'ouvrent au toucher. L'écran suivant reste le même
/// que pour un billet : FedaPay réclame l'opérateur et le numéro,
/// KKiaPay encaisse dans sa propre feuille.
class ColisPaymentPage extends StatelessWidget {
  const ColisPaymentPage({super.key});

  @override
  Widget build(BuildContext context) => BlocProvider(
    create: (_) => getIt<ColisPaymentCubit>(),
    child: const _PaymentBody(),
  );
}

class _PaymentBody extends StatefulWidget {
  const _PaymentBody();

  @override
  State<_PaymentBody> createState() => _ColisPaymentPageState();
}

class _ColisPaymentPageState extends State<_PaymentBody> {
  @override
  void initState() {
    super.initState();
    // Le catalogue est propre à cet envoi : le Wallet n'y figure que
    // si le corridor autorise l'encaissement au guichet, et les
    // encaisseurs que s'ils couvrent le pays du dépôt.
    final parcelUuid = context.read<ColisDraftCubit>().state.parcelUuid;
    if (parcelUuid != null) {
      unawaited(context.read<ColisPaymentCubit>().loadMethods(parcelUuid));
    }
  }

  /// Ouvre l'écran de l'encaisseur choisi.
  ///
  /// Deux chemins, comme pour un billet : KKiaPay encaisse dans sa
  /// propre feuille, tandis que FedaPay pousse la demande sur le
  /// téléphone et réclame donc l'opérateur et le numéro d'avance.
  void _open(BuildContext context, PaymentProvider provider, int due) {
    context.push(
      provider.collectsInApp
          ? AppRouter.colisGatewayPath
          : AppRouter.colisMomoPath,
      extra: ColisCheckoutArgs(gatewayId: provider.code, due: due),
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    final payments = context.watch<ColisPaymentCubit>().state;
    final providers = payments.catalog?.mobileMoneyProviders ?? const [];

    return BlocBuilder<ColisDraftCubit, ColisDraft>(
      builder: (context, draft) {
        // Le solde KORA ne se devine pas : tant que le compte n'est pas
        // lu, aucune part n'est portée au Wallet et l'encaisseur règle
        // la totalité. Un solde écrit en dur annonçait 1 000 F à qui
        // n'avait rien.
        const wallet = 0;
        final due = draft.total - wallet;

        return Scaffold(
          body: SafeArea(
            bottom: false,
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 18),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  ScreenHeader(
                    leading: const BrandMini(),
                    eyebrow: l10n.parcelsEyebrow,
                    title: l10n.parcelsTitle,
                  ),
                  Expanded(
                    child: ListView(
                      padding: const EdgeInsets.only(bottom: AppSpacing.lg),
                      children: [
                        // L'en-tête de la maquette : trois lignes de
                        // texte, sans carte. Le bandeau qui tenait cette
                        // place pesait autant que le devis qu'il
                        // annonçait.
                        _PaymentHead(draft: draft),
                        const SizedBox(height: AppSpacing.md),
                        _DueCard(draft: draft),
                        const SizedBox(height: AppSpacing.sm),
                        // La carte Wallet a été retirée : elle annonçait
                        // un solde de 1 000 F qui n'existait nulle part
                        // et appliquait une déduction de zéro. Elle
                        // reviendra quand le vrai compte sera lu.
                        if (due > 0) ...[
                          const SizedBox(height: AppSpacing.md),
                          Padding(
                            padding: const EdgeInsets.only(left: 4),
                            child: Text(
                              l10n.colisOperators,
                              style: TextStyle(
                                color: context.koraTitleColor,
                                fontSize: 14,
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                          ),
                          const SizedBox(height: 8),
                          // Les mêmes cartes que « Comment souhaitez-vous
                          // payer ? » du parcours billet : le voyageur a
                          // déjà réglé un voyage par ces encaisseurs, et
                          // deux présentations pour un seul geste lui
                          // feraient croire à deux paiements.
                          //
                          // Le choix ne se coche plus : la carte ouvre
                          // directement l'écran de l'encaisseur, comme
                          // pour un billet.
                          for (final provider in providers) ...[
                            PaymentMethodTile(
                              code: PaymentCatalog.mobileMoneyCode,
                              title: provider.label,
                              lead: l10n.paymentMethodMomo,
                              logoAsset: PaymentMethodTile.logoOf(
                                provider.code,
                              ),
                              logoFillsTile: PaymentMethodTile.fillsTile(
                                provider.code,
                              ),
                              onTap: () => _open(context, provider, due),
                            ),
                            const SizedBox(height: 10),
                          ],
                          // Le catalogue peut être vide : aucun
                          // encaisseur n'est activé pour ce pays, ou le
                          // serveur n'a pas répondu. On le dit, plutôt
                          // que de laisser un trou sous le titre.
                          if (providers.isEmpty && !payments.isBusy)
                            ColisNote(
                              icon: Icons.credit_card_off_outlined,
                              title: l10n.colisNoGatewayTitle,
                              message:
                                  payments.message ?? l10n.colisNoGatewayText,
                            ),
                        ],
                        const SizedBox(height: AppSpacing.sm),
                        // Ce que le règlement déclenche, dit avant de
                        // choisir par où payer : la référence officielle
                        // et le code de retrait en dépendent.
                        _RegistrationNote(text: l10n.colisAfterPaymentNote),
                        // La mention « démonstration » a disparu : le
                        // règlement part vraiment chez l'encaisseur, et
                        // promettre le contraire serait faux.
                        const SizedBox(height: AppSpacing.sm),
                        // Revenir au devis se dit en lien, pas en
                        // bouton : c'est la sortie de l'écran, et un
                        // second pavé à côté du premier ferait deux
                        // actions de même poids.
                        Center(
                          child: InkWell(
                            onTap: () => context.pop(),
                            borderRadius: BorderRadius.circular(AppRadius.pill),
                            child: Padding(
                              padding: const EdgeInsets.symmetric(
                                horizontal: 10,
                                vertical: 8,
                              ),
                              child: Row(
                                mainAxisSize: MainAxisSize.min,
                                children: [
                                  Icon(
                                    Icons.edit_note_rounded,
                                    size: 17,
                                    color: koraColors.textMuted,
                                  ),
                                  const SizedBox(width: 6),
                                  Flexible(
                                    child: Text(
                                      l10n.colisEditQuote,
                                      maxLines: 1,
                                      overflow: TextOverflow.ellipsis,
                                      style: TextStyle(
                                        color: koraColors.textMuted,
                                        fontSize: 13,
                                        fontWeight: FontWeight.w700,
                                      ),
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ),
                        ),
                        const SizedBox(height: AppSpacing.md),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ),
        );
      },
    );
  }
}

/// L'en-tête de l'écran : d'où vient ce montant, et sur quoi il porte.
///
/// Le bleu digital et le bouclier disent en une ligne que le devis a été
/// arrêté au hub, pesée faite — c'est ce qui autorise à encaisser.
class _PaymentHead extends StatelessWidget {
  const _PaymentHead({required this.draft});

  final ColisDraft draft;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        Row(
          children: [
            const Icon(
              Icons.verified_user_outlined,
              size: 17,
              color: AppColors.digital,
            ),
            const SizedBox(width: 6),
            Expanded(
              child: Text(
                l10n.colisQuoteIssued.toUpperCase(),
                style: AppTextStyles.eyebrow(AppColors.digital),
              ),
            ),
          ],
        ),
        const SizedBox(height: 5),
        Text(
          l10n.colisPaymentTitle,
          style: TextStyle(
            color: context.koraTitleColor,
            fontSize: 23,
            height: 1.15,
            fontWeight: FontWeight.w900,
          ),
        ),
        const SizedBox(height: 4),
        Text(
          l10n.colisPaymentSubtitle(
            draft.originHub?.city ?? '',
            draft.destinationHub?.city ?? '',
          ),
          style: TextStyle(
            color: koraColors.textMuted,
            fontSize: 13,
            height: 1.4,
          ),
        ),
      ],
    );
  }
}

/// Le montant dû, repris du devis certifié.
///
/// Le corridor en tête, le poids facturé en pastille, les deux lignes de
/// frais dans un encart gris, et le total seul au-dessous : c'est la
/// construction de la maquette, et elle fait lire le total en dernier.
class _DueCard extends StatelessWidget {
  const _DueCard({required this.draft});

  final ColisDraft draft;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: koraColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.md),
        boxShadow: kColisCardShadow,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text(
                      l10n.colisCorridorTitle.toUpperCase(),
                      style: AppTextStyles.eyebrow(koraColors.textMuted),
                    ),
                    const SizedBox(height: 3),
                    Row(
                      children: [
                        Flexible(
                          child: Text(
                            draft.originHub?.city ?? '',
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: TextStyle(
                              color: context.koraTitleColor,
                              fontSize: 15,
                              fontWeight: FontWeight.w900,
                            ),
                          ),
                        ),
                        const SizedBox(width: 6),
                        Icon(
                          Icons.arrow_forward_rounded,
                          size: 15,
                          color: koraColors.textMuted,
                        ),
                        const SizedBox(width: 6),
                        Flexible(
                          child: Text(
                            draft.destinationHub?.city ?? '',
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: TextStyle(
                              color: context.koraTitleColor,
                              fontSize: 15,
                              fontWeight: FontWeight.w900,
                            ),
                          ),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 8),
              // Le poids facturé, en pastille grise : c'est lui qui
              // explique le montant, et il doit se lire à côté.
              Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: 10,
                  vertical: 5,
                ),
                decoration: BoxDecoration(
                  color: koraColors.background,
                  borderRadius: BorderRadius.circular(AppRadius.pill),
                ),
                child: Text(
                  l10n.colisBalanceTag(colisWeightText(draft.billableWeightKg)),
                  style: TextStyle(
                    color: context.koraTitleColor,
                    fontSize: 11,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 12),
          // Le détail du devis, tel que le serveur l'a arrêté : hors
          // taxe et TVA, ce que portera la facture.
          //
          // Il affichait « fret + scellé » pris de la grille locale,
          // deux lignes qui ne s'additionnaient plus au total depuis
          // que celui-ci vient du serveur : 1 500 + 300 sous un total
          // de 1 200. Deux chiffres faux valent moins que pas de
          // détail du tout.
          if (draft.settledQuote case final quote?) ...[
            Container(
              padding: const EdgeInsets.all(11),
              decoration: colisInsetDecoration(context),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  ColisAmountRow(
                    label: l10n.colisQuoteNet,
                    value: l10n.colisAmount(quote.net),
                  ),
                  const SizedBox(height: 8),
                  ColisAmountRow(
                    label: l10n.colisQuoteTax,
                    value: l10n.colisAmount(quote.tax),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 12),
          ],
          ColisAmountRow(
            label: l10n.colisTotalDue,
            value: l10n.colisAmount(draft.total),
            isTotal: true,
          ),
        ],
      ),
    );
  }
}

class _RegistrationNote extends StatelessWidget {
  const _RegistrationNote({required this.text});

  final String text;

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;

    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: koraColors.background,
        borderRadius: BorderRadius.circular(AppRadius.md),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Container(
            width: 28,
            height: 28,
            alignment: Alignment.center,
            decoration: BoxDecoration(
              color: AppColors.kora,
              borderRadius: BorderRadius.circular(AppRadius.sm),
            ),
            child: const Icon(
              Icons.lock_clock_outlined,
              size: 17,
              color: AppColors.gold,
            ),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Text(
              text,
              style: TextStyle(
                color: context.koraTitleColor,
                fontSize: 12.5,
                height: 1.45,
              ),
            ),
          ),
        ],
      ),
    );
  }
}
