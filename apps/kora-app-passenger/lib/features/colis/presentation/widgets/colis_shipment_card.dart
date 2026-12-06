import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../../../core/l10n/app_localization.dart';
import '../../../../core/utils/title_color.dart';
import '../../domain/entities/colis_parcel.dart';
import 'colis_surface.dart';

/// Un envoi de la liste, tel que `GET parcels` le rend.
///
/// **Elle n'affiche que ce qui a une source.** La carte des maquettes
/// montrait aussi la ligne, l'heure de dernière mise à jour, l'arrivée
/// estimée et une frise en trois étapes : la liste du serveur n'en
/// publie aucun. Les inventer ferait annoncer une heure d'arrivée que
/// personne n'a calculée.
///
/// Ce qui reste répond à la question qu'on se pose en ouvrant l'onglet :
/// où en est mon colis, et de quoi s'agit-il.
class ColisShipmentCard extends StatelessWidget {
  const ColisShipmentCard({
    required this.parcel,
    required this.onDetails,
    super.key,
  });

  final ColisParcel parcel;
  final VoidCallback onDetails;

  Future<void> _copyReference(BuildContext context) async {
    final reference = parcel.reference;
    if (reference == null) return;

    final confirmation = context.l10n.parcelsReferenceCopied;
    await Clipboard.setData(ClipboardData(text: reference));
    if (context.mounted) KoraToaster.show(context, confirmation);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final reference = parcel.reference;

    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: Material(
        color: koraColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.md),
        child: InkWell(
          onTap: onDetails,
          borderRadius: BorderRadius.circular(AppRadius.md),
          child: Container(
            padding: const EdgeInsets.all(14),
            decoration: BoxDecoration(
              borderRadius: BorderRadius.circular(AppRadius.md),
              boxShadow: kColisCardShadow,
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              mainAxisSize: MainAxisSize.min,
              children: [
                Row(
                  children: [
                    KoraTag(
                      label: l10n.colisState(parcel.status),
                      variant: parcel.isWeighed
                          ? KoraTagVariant.outline
                          : KoraTagVariant.success,
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        // Un dossier déposé n'a pas encore de
                        // référence : elle naît au paiement, et le dire
                        // vaut mieux qu'un espace vide.
                        reference ?? l10n.colisNoReferenceYet,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        textAlign: TextAlign.end,
                        style: TextStyle(
                          color: koraColors.textMuted,
                          fontSize: 11,
                          fontWeight: FontWeight.w700,
                          // Une référence se relit caractère par
                          // caractère quand on la dicte au guichet.
                          fontFeatures: const [FontFeature.tabularFigures()],
                        ),
                      ),
                    ),
                    if (reference != null) ...[
                      const SizedBox(width: 4),
                      InkWell(
                        onTap: () => _copyReference(context),
                        borderRadius: BorderRadius.circular(6),
                        child: Padding(
                          padding: const EdgeInsets.all(3),
                          child: Icon(
                            Icons.copy_rounded,
                            size: 14,
                            color: koraColors.textMuted,
                          ),
                        ),
                      ),
                    ],
                  ],
                ),
                const SizedBox(height: 12),
                Row(
                  children: [
                    Container(
                      width: 30,
                      height: 30,
                      alignment: Alignment.center,
                      decoration: BoxDecoration(
                        color: koraColors.background,
                        borderRadius: BorderRadius.circular(9),
                      ),
                      child: Icon(
                        Icons.inventory_2_outlined,
                        size: 16,
                        color: context.koraTitleColor,
                      ),
                    ),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Text(
                            [?parcel.origin, ?parcel.destination].join(' → '),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: TextStyle(
                              color: context.koraTitleColor,
                              fontSize: 14,
                              fontWeight: FontWeight.w900,
                            ),
                          ),
                          const SizedBox(height: 2),
                          Text(
                            l10n.colisWeightWithUnit(
                              (parcel.weightGrams / 1000).toStringAsFixed(1),
                            ),
                            style: AppTextStyles.caption(koraColors.textMuted),
                          ),
                        ],
                      ),
                    ),
                    Icon(
                      Icons.chevron_right_rounded,
                      color: koraColors.textMuted,
                    ),
                  ],
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
