import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:go_router/go_router.dart';

import '../../../../core/l10n/app_localization.dart';
import '../../../../core/router/app_router.dart';
import '../../../../core/utils/title_color.dart';
import '../../../../core/widgets/brand_mini.dart';
import '../../../../core/widgets/screen_header.dart';
import '../../data/datasources/colis_network_mock.dart';
import '../bloc/colis_draft_cubit.dart';
import '../widgets/colis_banner.dart';
import '../widgets/colis_cancel_action.dart';
import '../widgets/colis_surface.dart';

/// Écran 07 — « Poids confirmé & devis final ».
///
/// Le guichet a pesé. Tout ce que l'app annonçait jusqu'ici était une
/// estimation ; à partir d'ici, c'est un montant dû. L'écran met les deux
/// poids côte à côte plutôt que de remplacer l'un par l'autre en silence :
/// un voyageur qui paie 500 F de plus qu'annoncé doit voir pourquoi.
class ColisQuotePage extends StatefulWidget {
  const ColisQuotePage({super.key});

  @override
  State<ColisQuotePage> createState() => _ColisQuotePageState();
}

class _ColisQuotePageState extends State<ColisQuotePage> {
  @override
  void initState() {
    super.initState();
    // La pesée du guichet, simulée : la balance trouve 400 g de plus que
    // le déclaratif, ce qui est l'ordinaire d'un emballage oublié dans
    // l'estimation.
    //
    // Cette simulation ne vaut plus que pour les écrans qui n'ont pas
    // encore de dossier serveur. Dès qu'un colis existe côté escale,
    // c'est `GET parcels/{uuid}` qui a donné le poids et le montant, et
    // les écraser ici ferait payer un prix que personne n'a arrêté.
    final cubit = context.read<ColisDraftCubit>();
    if (cubit.state.parcelUuid == null &&
        cubit.state.certifiedWeightKg == null) {
      cubit.confirmWeight(cubit.state.declaredWeightKg + 0.4);
    }
  }

  /// Abandonne l'envoi pesé, puis rentre : le devis affiché ne vaut
  /// plus rien une fois le dossier fermé.
  Future<void> _cancel(BuildContext context, String parcelUuid) async {
    final cancelled = await confirmColisCancel(context, parcelUuid: parcelUuid);

    if (!cancelled || !context.mounted) return;

    context.go('/colis');
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    return BlocBuilder<ColisDraftCubit, ColisDraft>(
      builder: (context, draft) {
        final origin = draft.originHub;
        final destination = draft.destinationHub;

        // Le reclassement tarifaire : l'écart de poids n'a d'importance
        // que s'il change de tranche. Sinon, c'est un détail de balance.
        final declaredFee = colisTransportFee(
          originCity: origin?.city ?? '',
          destinationCity: destination?.city ?? '',
          weightKg: draft.declaredWeightKg,
        );
        final reclassified = draft.transportFee > declaredFee;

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
                        ColisBanner(
                          icon: Icons.scale_rounded,
                          tag: l10n.colisWeightCertifiedTag,
                          tagVariant: KoraTagVariant.success,
                          // Le comptoir quand le serveur le nomme,
                          // sinon le lieu : la légende restait vide
                          // pour un hub venu de l'API.
                          caption: origin == null
                              ? ''
                              : (origin.counter.isEmpty
                                    ? origin.label
                                    : origin.counter),
                          title: l10n.colisWeighedTitle,
                          text: l10n.colisWeighedText,
                        ),
                        const SizedBox(height: AppSpacing.md),
                        // Le devis chiffre un trajet : sans lui à
                        // l'écran, le montant ne se vérifie pas.
                        _AxisCard(draft: draft),
                        const SizedBox(height: AppSpacing.sm),
                        _WeighingCard(
                          nature: _natureLabel(l10n, draft.nature),
                          declared: draft.declaredWeightKg,
                          certified: draft.certifiedWeightKg ?? 0,
                          gap: draft.weightGapKg,
                          reclassified: reclassified,
                        ),
                        const SizedBox(height: AppSpacing.sm),
                        _PricingCard(draft: draft),
                        const SizedBox(height: AppSpacing.sm),
                        // Le reçu et l'étiquette naissent du paiement,
                        // pas de la pesée : l'écran le redit avant de
                        // demander l'argent.
                        ColisNote(
                          icon: Icons.receipt_long_outlined,
                          title: l10n.colisReferenceOnPaymentTitle,
                          message: l10n.colisReferenceOnPaymentText,
                        ),
                        // Les moyens de paiement ne s'annoncent plus
                        // ici : l'écran suivant les liste, et ceux du
                        // serveur, pas une vignette décorative.
                        //
                        // Le pied défile avec le contenu : épinglé en
                        // bas, il recouvrait la fin de la liste.
                        const SizedBox(height: AppSpacing.md),
                        // Le montant dans le libellé : la maquette ne
                        // fait pas appuyer sur « payer » sans redire
                        // combien.
                        KoraButton(
                          label: l10n.colisPayFinalQuote(
                            l10n.colisAmount(draft.total),
                          ),
                          icon: Icons.arrow_forward_rounded,
                          iconPosition: KoraButtonIconPosition.edges,
                          onPressed: () =>
                              context.push(AppRouter.colisPaymentPath),
                        ),
                        // Renoncer, tant que rien n'est encaissé : le
                        // serveur accepte encore l'annulation d'un
                        // colis pesé, et la refusera dès le paiement.
                        // C'est donc ici le dernier écran qui peut
                        // l'offrir.
                        //
                        // Le mot seul, comme à chaque étape du
                        // parcours : ni pictogramme ni contour.
                        if (draft.parcelUuid case final parcelUuid?)
                          Align(
                            alignment: Alignment.center,
                            child: TextButton(
                              onPressed: () =>
                                  unawaited(_cancel(context, parcelUuid)),
                              style: TextButton.styleFrom(
                                foregroundColor: AppColors.danger.withValues(
                                  alpha: 0.7,
                                ),
                                padding: const EdgeInsets.symmetric(
                                  horizontal: AppSpacing.md,
                                  vertical: 6,
                                ),
                                minimumSize: Size.zero,
                                tapTargetSize: MaterialTapTargetSize.shrinkWrap,
                                textStyle: const TextStyle(
                                  fontSize: 13,
                                  fontWeight: FontWeight.w600,
                                ),
                              ),
                              child: Text(l10n.colisCancelAction),
                            ),
                          ),
                        const SizedBox(height: 10),
                        // L'assistance ne se redit pas ici : le bouton
                        // flottant la porte sur tout le parcours, et
                        // deux entrées pour le même secours encombrent
                        // le bas de l'écran.
                        Text(
                          l10n.colisQuoteHint,
                          textAlign: TextAlign.center,
                          style: AppTextStyles.caption(koraColors.textMuted),
                        ),
                        const SizedBox(height: 6),
                        // Repartir sans payer reste possible : le devis
                        // attend au guichet. En lien, pas en bouton —
                        // deux boutons suffisent en bas d'écran.
                        Center(
                          child: InkWell(
                            onTap: () => context.go('/colis'),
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
                                    Icons.chevron_left_rounded,
                                    size: 18,
                                    color: koraColors.textMuted,
                                  ),
                                  const SizedBox(width: 4),
                                  Flexible(
                                    child: Text(
                                      l10n.colisBackHome,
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

/// Les deux poids, face à face : ce qui était annoncé, ce qui a été lu.
class _WeighingCard extends StatelessWidget {
  const _WeighingCard({
    required this.nature,
    required this.declared,
    required this.certified,
    required this.gap,
    required this.reclassified,
  });

  /// La nature déclarée, telle que l'agent l'a vérifiée au guichet.
  final String nature;

  final double declared;
  final double certified;
  final double gap;

  /// Le colis a changé de tranche tarifaire à cause de l'écart.
  final bool reclassified;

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
            children: [
              Icon(Icons.scale_outlined, size: 17, color: koraColors.textMuted),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  l10n.colisWeighingCardTitle,
                  style: TextStyle(
                    color: context.koraTitleColor,
                    fontSize: 14,
                    fontWeight: FontWeight.w900,
                  ),
                ),
              ),
              KoraTag(
                label: l10n.colisWeightGap(colisWeightText(gap)),
                variant: KoraTagVariant.gold,
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.md),
          Container(
            padding: const EdgeInsets.all(10),
            decoration: colisInsetDecoration(context),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(
                  child: _WeightBox(
                    label: l10n.colisDeclaredWeightLabel,
                    weight: declared,
                    caption: l10n.colisDeclaredOnline,
                    strong: false,
                  ),
                ),
                const SizedBox(width: 10),
                Expanded(
                  child: _WeightBox(
                    label: l10n.colisCertifiedWeightLabel,
                    weight: certified,
                    caption: l10n.colisCertifiedScale,
                    strong: true,
                  ),
                ),
              ],
            ),
          ),
          if (reclassified) ...[
            const SizedBox(height: 10),
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Icon(
                  Icons.info_outline_rounded,
                  size: 15,
                  color: AppColors.gold,
                ),
                const SizedBox(width: 7),
                Expanded(
                  child: Text(
                    l10n.colisReclassifiedText,
                    style: AppTextStyles.caption(koraColors.textMuted),
                  ),
                ),
              ],
            ),
          ],
          // L'écart de pesée s'explique : emballage renforcé, et non
          // une balance qui dérive.
          const SizedBox(height: 10),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Icon(
                Icons.info_outline_rounded,
                size: 15,
                color: koraColors.textMuted,
              ),
              const SizedBox(width: 7),
              Expanded(
                child: Text(
                  l10n.colisWeighingGapNote,
                  style: AppTextStyles.caption(koraColors.textMuted),
                ),
              ),
            ],
          ),
          const SizedBox(height: 10),
          Divider(height: 1, color: koraColors.line),
          const SizedBox(height: 10),
          // Ce que l'agent a vu dans le colis : le poids seul ne dit
          // pas que le contenu déclaré a été vérifié.
          //
          // Sans matricule d'agent : la pastille « Agent #742 » venait
          // des données de démonstration, et le serveur n'en publie
          // aucun — `ParcelResource` rend la date, le hub et la
          // catégorie de l'inspection, jamais qui l'a faite. Un numéro
          // inventé sur un document de pesée se recopie dans une
          // réclamation, où il ne correspond à personne.
          Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(
                l10n.colisNatureChecked,
                style: AppTextStyles.caption(koraColors.textMuted),
              ),
              const SizedBox(height: 2),
              Text(
                nature,
                style: TextStyle(
                  color: context.koraTitleColor,
                  fontSize: 13,
                  fontWeight: FontWeight.w800,
                ),
              ),
            ],
          ),
          const SizedBox(height: 8),
          Row(
            children: [
              const Icon(
                Icons.check_rounded,
                size: 15,
                color: AppColors.success,
              ),
              const SizedBox(width: 7),
              Expanded(
                child: Text(
                  l10n.colisVisualCompliance,
                  style: AppTextStyles.caption(koraColors.textMuted),
                ),
              ),
            ],
          ),
          const SizedBox(height: 10),
          Row(
            children: [
              const Icon(
                Icons.verified_outlined,
                size: 15,
                color: AppColors.success,
              ),
              const SizedBox(width: 7),
              Expanded(
                child: Text(
                  l10n.colisControlledBy,
                  style: AppTextStyles.caption(koraColors.textMuted),
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

/// Un poids encadré : son intitulé, sa valeur, son origine.
class _WeightBox extends StatelessWidget {
  const _WeightBox({
    required this.label,
    required this.weight,
    required this.caption,
    required this.strong,
  });

  final String label;
  final double weight;
  final String caption;

  /// Le poids qui fait foi se détache ; l'autre n'est plus qu'un
  /// souvenir de l'estimation.
  final bool strong;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 10),
      decoration: BoxDecoration(
        color: strong
            ? AppColors.gold.withValues(alpha: 0.12)
            : koraColors.background,
        borderRadius: BorderRadius.circular(12),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(label, style: AppTextStyles.caption(koraColors.textMuted)),
          const SizedBox(height: 4),
          Row(
            crossAxisAlignment: CrossAxisAlignment.baseline,
            textBaseline: TextBaseline.alphabetic,
            children: [
              Text(
                colisWeightText(weight),
                style: TextStyle(
                  color: context.koraTitleColor,
                  fontSize: 20,
                  fontWeight: FontWeight.w900,
                ),
              ),
              const SizedBox(width: 4),
              Text(
                l10n.colisWeightUnit,
                style: AppTextStyles.caption(koraColors.textMuted),
              ),
            ],
          ),
          const SizedBox(height: 2),
          Text(caption, style: AppTextStyles.caption(koraColors.textMuted)),
        ],
      ),
    );
  }
}

/// Le détail du montant dû, ligne à ligne.
class _PricingCard extends StatelessWidget {
  const _PricingCard({required this.draft});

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
            children: [
              Icon(Icons.sell_outlined, size: 17, color: koraColors.textMuted),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  l10n.colisPricingTitle,
                  style: TextStyle(
                    color: context.koraTitleColor,
                    fontSize: 14,
                    fontWeight: FontWeight.w900,
                  ),
                ),
              ),
              KoraTag(
                label: l10n.colisPaymentExpected,
                variant: KoraTagVariant.outline,
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.md),
          // Le devis du serveur se détaille en hors-taxe et TVA : c'est
          // ce que portera la facture. La grille locale, elle, se lit
          // en transport, scellé et assurance — deux décompositions qui
          // ne se mélangent pas.
          if (draft.settledQuote case final quote?) ...[
            ColisAmountRow(
              label: l10n.colisQuoteNet,
              value: l10n.colisAmount(quote.net),
            ),
            const SizedBox(height: 9),
            ColisAmountRow(
              label: l10n.colisQuoteTax,
              value: l10n.colisAmount(quote.tax),
            ),
          ] else ...[
            ColisAmountRow(
              label: l10n.colisTransportFee(
                draft.destinationHub?.city ?? '',
                colisWeightText(draft.billableWeightKg),
              ),
              value: l10n.colisAmount(draft.transportFee),
            ),
            const SizedBox(height: 9),
            ColisAmountRow(
              label: l10n.colisPackagingFee,
              value: l10n.colisAmount(kColisSealFee),
            ),
            const SizedBox(height: 9),
            ColisAmountRow(
              label: l10n.colisInsuranceFee,
              value: l10n.colisInsuranceFree,
              valueColor: AppColors.success,
            ),
          ],
          const SizedBox(height: 11),
          Divider(height: 1, color: koraColors.line),
          const SizedBox(height: 11),
          ColisAmountRow(
            label: l10n.colisNetDue,
            value: l10n.colisAmount(draft.total),
            isTotal: true,
          ),
          const SizedBox(height: 3),
          Text(
            l10n.colisTaxesIncluded,
            style: AppTextStyles.caption(koraColors.textMuted),
          ),
        ],
      ),
    );
  }
}

/// Le libellé d'une nature de colis.
///
/// Un `switch` plutôt qu'une clé lue dynamiquement : `translate` ne
/// s'emploie que depuis la couche de traduction, et une clé passée en
/// donnée échappe de toute façon au compilateur.
String _natureLabel(AppLocalization l10n, ColisNature nature) =>
    switch (nature) {
      ColisNature.clothing => l10n.colisNatureClothing,
      ColisNature.documents => l10n.colisNatureDocuments,
      ColisNature.electronics => l10n.colisNatureElectronics,
      ColisNature.other => l10n.colisNatureOther,
    };

/// L'axe emprunté : d'où part le colis, où il est attendu.
class _AxisCard extends StatelessWidget {
  const _AxisCard({required this.draft});

  final ColisDraft draft;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final origin = draft.originHub;
    final destination = draft.destinationHub;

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
            children: [
              Expanded(
                child: Text(
                  l10n.colisAxisTitle,
                  style: TextStyle(
                    color: context.koraTitleColor,
                    fontSize: 13,
                    fontWeight: FontWeight.w900,
                  ),
                ),
              ),
              KoraTag(
                label: l10n.colisDirectDeparture,
                variant: KoraTagVariant.outline,
              ),
            ],
          ),
          const SizedBox(height: 11),
          // Les deux bouts sont reliés par un fil : sans lui, deux
          // pastilles flottaient l'une sous l'autre et rien ne disait
          // que c'était un trajet. C'est la ligne qui fait l'axe.
          _AxisPoint(
            label: l10n.colisOriginHubLabel,
            city: origin?.city ?? '',
            hub: _hubLine(origin),
            isOrigin: true,
            linked: true,
          ),
          _AxisPoint(
            label: l10n.colisDestinationHubLabel,
            city: destination?.city ?? '',
            hub: _hubLine(destination),
            isOrigin: false,
          ),
        ],
      ),
    );
  }
}

/// Un bout de l'axe : sa pastille, son intitulé, sa ville, son guichet.
/// Le guichet sous la ville : son nom, et le comptoir quand il y en a
/// un. Le tiret était écrit d'office, et un hub sans comptoir — tous
/// ceux que le serveur rend aujourd'hui — affichait « Cotonou — ».
String _hubLine(ColisHub? hub) {
  if (hub == null) return '';

  return hub.counter.isEmpty ? hub.name : '${hub.name} — ${hub.counter}';
}

class _AxisPoint extends StatelessWidget {
  const _AxisPoint({
    required this.label,
    required this.city,
    required this.hub,
    required this.isOrigin,
    this.linked = false,
  });

  final String label;
  final String city;
  final String hub;
  final bool isOrigin;

  /// Un fil descend de la pastille vers le point suivant.
  final bool linked;

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;

    return IntrinsicHeight(
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Column(
            children: [
              Padding(
                padding: const EdgeInsets.only(top: 5),
                child: Container(
                  width: 9,
                  height: 9,
                  decoration: BoxDecoration(
                    // Marine au départ, doré à l'arrivée : la même
                    // grammaire que les champs d'itinéraire de l'étape 1.
                    color: isOrigin ? AppColors.kora : AppColors.gold,
                    shape: BoxShape.circle,
                  ),
                ),
              ),
              if (linked)
                Expanded(
                  child: Container(
                    width: 2,
                    margin: const EdgeInsets.symmetric(vertical: 3),
                    color: koraColors.line,
                  ),
                ),
            ],
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Padding(
              padding: EdgeInsets.only(bottom: linked ? 12 : 0),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(
                    label.toUpperCase(),
                    style: AppTextStyles.eyebrow(koraColors.textMuted),
                  ),
                  const SizedBox(height: 2),
                  Text(
                    city,
                    style: TextStyle(
                      color: context.koraTitleColor,
                      fontSize: 14,
                      fontWeight: FontWeight.w900,
                    ),
                  ),
                  const SizedBox(height: 1),
                  Text(hub, style: AppTextStyles.caption(koraColors.textMuted)),
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }
}
