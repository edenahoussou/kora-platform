import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../core/widgets/traveller_form.dart';
import '../../../ops/domain/entities/depart.dart';
import '../../../ops/domain/entities/stop.dart';
import '../../domain/entities/onboard_sale.dart';
import '../cubit/onboard_sale_cubit.dart';

/// Troisième étape : qui monte.
///
/// Même formulaire que le guichet ([TravellerForm]) — un bloc par place,
/// qui bascule en version internationale (pièce, nationalité, naissance,
/// vaccination) dès que le trajet franchit une frontière. Le formulaire se
/// charge de la saisie et de la case de confirmation d'exactitude ; cette
/// vue ne fait que le brancher sur le [OnboardSaleCubit].
class VenteVoyageurView extends StatelessWidget {
  const VenteVoyageurView({required this.depart, super.key});

  final Depart depart;

  /// Ligne internationale : le manifeste frontière réclame une pièce.
  /// Déduite des arrêts du départ — plusieurs pays sur le trajet.
  bool get _international {
    final Set<String> countries = depart.stops
        .map((Stop stop) => stop.country)
        .whereType<String>()
        .toSet();

    return countries.length > 1;
  }

  @override
  Widget build(BuildContext context) {
    final OnboardSaleCubit cubit = context.read<OnboardSaleCubit>();
    final OnboardSaleState state = context.watch<OnboardSaleCubit>().state;

    final List<String> seatLabels = state.selectedSeatCodes.toList();

    return TravellerForm(
      seatLabels: seatLabels,
      international: _international,
      errorMessage: state.errorMessage,
      submitLabel: 'Voir le récapitulatif',
      // Retour depuis le récapitulatif (« Modifier ») : la saisie revient.
      initialEntries: state.travellers
          .where((OnboardTraveller t) => t.seatCode != null)
          .map(_toEntry)
          .toList(),
      onBack: cubit.back,
      onSubmit: (List<TravellerEntry> entries) {
        cubit.submitTravellers(entries.map(_toOnboardTraveller).toList());
      },
    );
  }

  static TravellerEntry _toEntry(OnboardTraveller t) {
    return TravellerEntry(
      firstName: t.firstName ?? t.fullName,
      lastName: t.lastName ?? '',
      phone: t.phone,
      seatCode: t.seatCode!,
      email: t.email,
      docType: switch (t.documentType) {
        TravelDocumentType.nationalId => TravellerDocType.nationalId,
        TravelDocumentType.biometricCard => TravellerDocType.biometricCard,
        TravelDocumentType.passport => TravellerDocType.passport,
        TravelDocumentType.consularCard => TravellerDocType.consularCard,
        null => null,
      },
      documentNumber: t.documentNumber,
      nationalityCode: t.nationality,
      birthDate: t.birthDate,
      yellowFeverVaccinated: t.yellowFeverVaccinated,
    );
  }

  /// Tout ce que le formulaire a saisi part au serveur — le manifeste
  /// frontière en a besoin. Une valeur vide vaut absence.
  static OnboardTraveller _toOnboardTraveller(TravellerEntry e) {
    return OnboardTraveller(
      fullName: e.fullName,
      firstName: e.firstName,
      lastName: e.lastName,
      phone: e.phone,
      seatCode: e.seatCode,
      email: _orNull(e.email),
      documentType: switch (e.docType) {
        TravellerDocType.nationalId => TravelDocumentType.nationalId,
        TravellerDocType.biometricCard => TravelDocumentType.biometricCard,
        TravellerDocType.passport => TravelDocumentType.passport,
        TravellerDocType.consularCard => TravelDocumentType.consularCard,
        null => null,
      },
      documentNumber: _orNull(e.documentNumber),
      nationality: _orNull(e.nationalityCode),
      birthDate: e.birthDate,
      yellowFeverVaccinated: e.yellowFeverVaccinated,
    );
  }

  static String? _orNull(String? value) {
    final String? trimmed = value?.trim();

    return (trimmed == null || trimmed.isEmpty) ? null : trimmed;
  }
}
