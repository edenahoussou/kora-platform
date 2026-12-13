import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../core/widgets/traveller_form.dart';
import '../../domain/entities/guichet_traveller.dart';
import '../cubit/guichet_sale_cubit.dart';

/// Saisie de l'identité des voyageurs du guichet — simple habillage du
/// [TravellerForm] partagé (identique à l'app passager), branché sur le
/// [GuichetSaleCubit]. Un voyageur par siège choisi.
class GuichetVoyageursView extends StatelessWidget {
  const GuichetVoyageursView({super.key});

  @override
  Widget build(BuildContext context) {
    final GuichetSaleCubit cubit = context.read<GuichetSaleCubit>();
    final GuichetSaleState state = context.watch<GuichetSaleCubit>().state;

    final List<String> seatLabels = state.selectedSeatCodes.toList();
    final bool international = state.departure?.isInternational ?? false;

    return TravellerForm(
      seatLabels: seatLabels,
      international: international,
      errorMessage: state.errorMessage,
      isSubmitting: state.busy == GuichetSaleBusy.booking,
      // Retour depuis le paiement : la saisie déjà envoyée revient.
      initialEntries: state.travellers.map(_toEntry).toList(),
      submitLabel: 'Enregistrer et payer',
      onBack: cubit.back,
      onSubmit: (List<TravellerEntry> entries) {
        unawaited(
          cubit.submitTravellers(entries.map(_toGuichetTraveller).toList()),
        );
      },
    );
  }

  static TravellerEntry _toEntry(GuichetTraveller t) {
    return TravellerEntry(
      firstName: t.firstName,
      lastName: t.lastName,
      phone: t.phone,
      seatCode: t.seatCode,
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

  static GuichetTraveller _toGuichetTraveller(TravellerEntry e) {
    return GuichetTraveller(
      firstName: e.firstName,
      lastName: e.lastName,
      phone: e.phone,
      seatCode: e.seatCode,
      email: e.email,
      documentType: switch (e.docType) {
        TravellerDocType.nationalId => TravelDocumentType.nationalId,
        TravellerDocType.biometricCard => TravelDocumentType.biometricCard,
        TravellerDocType.passport => TravelDocumentType.passport,
        TravellerDocType.consularCard => TravelDocumentType.consularCard,
        null => null,
      },
      documentNumber: e.documentNumber,
      nationality: e.nationalityCode,
      birthDate: e.birthDate,
      yellowFeverVaccinated: e.yellowFeverVaccinated,
    );
  }
}
