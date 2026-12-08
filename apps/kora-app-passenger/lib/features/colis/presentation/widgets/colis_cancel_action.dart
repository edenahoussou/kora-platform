import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../../../core/di/injector.dart';
import '../../../../core/l10n/app_localization.dart';
import '../bloc/colis_parcel_cubit.dart';

/// L'abandon d'un envoi, demandé puis exécuté.
///
/// `POST parcels/{uuid}/cancel` ferme le dossier sans retour possible :
/// le serveur n'a aucune route pour le rouvrir, et la référence
/// logistique n'est pas réattribuée. On confirme donc avant.
///
/// La modale est celle de la déconnexion — [KoraDialogs.confirm], aux
/// couleurs de KORA, boutons **empilés**. Côte à côte sur une
/// demi-largeur, « Garder l'envoi » et « Annuler l'envoi » se
/// tronquaient l'un et l'autre en « Garder l'en… » : on ne lisait plus
/// laquelle des deux réponses engageait.
///
/// Le serveur reste seul juge : il n'accepte que `preregistered` et
/// `weighed`. Entre le moment où l'écran s'affiche et celui où le
/// voyageur appuie, le guichet a pu encaisser ; l'échec se lit alors
/// tel que le serveur le formule.
///
/// [parcels] est le cubit de l'écran appelant, quand il en tient un :
/// son état se met alors à jour avec le dossier fermé. Sans lui, un
/// cubit est ouvert pour la seule requête, puis refermé — c'est le cas
/// des écrans qui quittent aussitôt.
Future<bool> confirmColisCancel(
  BuildContext context, {
  required String parcelUuid,
  ColisParcelCubit? parcels,
}) async {
  final l10n = context.l10n;

  final confirmed = await KoraDialogs.confirm(
    context,
    title: l10n.colisCancelTitle,
    description: l10n.colisCancelText,
    confirmLabel: l10n.colisCancelConfirm,
    cancelLabel: l10n.colisCancelKeep,
    buttonsAxis: Axis.vertical,
  );

  if (!confirmed || !context.mounted) return false;

  final cubit = parcels ?? getIt<ColisParcelCubit>();
  final cancelled = await cubit.cancel(parcelUuid);
  final message = cubit.state.message;

  if (parcels == null) await cubit.close();

  if (!context.mounted) return cancelled != null;

  KoraToaster.show(
    context,
    cancelled != null
        ? l10n.colisCancelDone
        : message ?? l10n.colisCancelFailed,
  );

  return cancelled != null;
}
