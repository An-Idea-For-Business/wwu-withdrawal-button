<?php
/**
 * Ready-to-paste legal clauses for the documents that must be updated
 * (requirement 6): pre-contractual information, general terms, privacy policy.
 *
 * These are practical templates, NOT legal advice. Italian and English are
 * provided in full; other languages fall back to English with a review note.
 * Every clause ends with a reminder to have local counsel review it.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Legal;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Legal clause provider.
 */
final class ClauseLibrary {

	/**
	 * Option holding merchant clause overrides, shape `[ type => [ lang => text ] ]`.
	 * Autoload:no — read only when a clause is rendered (Compliance page or the
	 * [webwakeupwdb_info] shortcode). Empty / absent means the built-in template is used.
	 *
	 * @var string
	 */
	public const OPTION = 'webwakeupwdb_clauses';

	/**
	 * Clause text keyed by type then language.
	 *
	 * @var array<string,array<string,string>>
	 */
	private const CLAUSES = array(
		'precontractual' => array(
			'it' => 'Diritto di recesso — Hai il diritto di recedere dal contratto entro {days} giorni senza fornire alcuna motivazione. Oltre al modulo di recesso tipo (Allegato I, parte B), puoi esercitare il recesso direttamente online tramite l\'apposita funzione "Recedere dal contratto qui", disponibile nella tua area ordini per tutta la durata del periodo di recesso.',
			'en' => 'Right of withdrawal — You have the right to withdraw from this contract within {days} days without giving any reason. In addition to the model withdrawal form (Annex I, part B), you may exercise your withdrawal directly online using the dedicated "Withdraw from contract here" function, available in your order area throughout the withdrawal period.',
			'de' => 'Widerrufsrecht — Sie haben das Recht, binnen {days} Tagen ohne Angabe von Gründen diesen Vertrag zu widerrufen. Zusätzlich zum Muster-Widerrufsformular (Anhang I, Teil B) können Sie den Widerruf direkt online über die Funktion „Vertrag widerrufen“ erklären, die Ihnen in Ihrem Bestellbereich während der gesamten Widerrufsfrist zur Verfügung steht.',
			'fr' => 'Droit de rétractation — Vous avez le droit de vous rétracter du présent contrat dans un délai de {days} jours sans donner de motif. Outre le formulaire type de rétractation (annexe I, partie B), vous pouvez exercer votre droit directement en ligne au moyen de la fonction « renoncer au contrat ici », disponible dans votre espace commandes pendant toute la durée du délai de rétractation.',
			'es' => 'Derecho de desistimiento — Tiene derecho a desistir de este contrato en un plazo de {days} días sin necesidad de justificación. Además del modelo de formulario de desistimiento (anexo I, parte B), puede ejercer el desistimiento directamente en línea mediante la función «desistir del contrato aquí», disponible en su área de pedidos durante todo el periodo de desistimiento.',
			'sv' => 'Ångerrätt — Du har rätt att frånträda detta avtal inom {days} dagar utan att ange något skäl. Utöver standardformuläret för ångerrätt (bilaga I, del B) kan du utöva ångerrätten direkt online med funktionen ”ångra avtalet här”, som finns i ditt orderområde under hela ångerfristen.',
		),
		'terms' => array(
			'it' => 'Modalità di recesso — Il recesso può essere esercitato tramite l\'apposito pulsante di recesso online ("Recedere dal contratto qui") disponibile nell\'area ordini del sito per tutta la durata del periodo di recesso, oppure utilizzando il modulo di recesso tipo (Allegato I, parte B). La conferma del recesso è seguita, senza indebito ritardo, da un avviso di ricevimento su supporto durevole comprensivo del contenuto della dichiarazione e della data e ora di trasmissione. Sono escluse modalità che rendano il recesso più difficile dell\'acquisto.',
			'en' => 'How to withdraw — You may exercise your right of withdrawal through the dedicated online withdrawal button ("Withdraw from contract here") available in the order area of the site throughout the withdrawal period, or by using the model withdrawal form (Annex I, part B). After confirmation, you will receive, without undue delay, an acknowledgement of receipt on a durable medium including the content of your statement and the date and time of its submission. No procedure that makes withdrawal more difficult than the purchase applies.',
			'de' => 'So widerrufen Sie — Sie können Ihr Widerrufsrecht über die Online-Widerrufsschaltfläche („Vertrag widerrufen“) im Bestellbereich der Website während der gesamten Widerrufsfrist ausüben oder das Muster-Widerrufsformular (Anhang I, Teil B) verwenden. Nach der Bestätigung erhalten Sie unverzüglich eine Eingangsbestätigung auf einem dauerhaften Datenträger, die den Inhalt Ihrer Erklärung sowie Datum und Uhrzeit der Übermittlung enthält. Es gilt kein Verfahren, das den Widerruf schwieriger macht als den Kauf.',
			'fr' => 'Comment vous rétracter — Vous pouvez exercer votre droit de rétractation au moyen du bouton de rétractation en ligne (« renoncer au contrat ici ») disponible dans l\'espace commandes du site pendant toute la durée du délai de rétractation, ou en utilisant le formulaire type de rétractation (annexe I, partie B). Après confirmation, vous recevez sans retard un accusé de réception sur un support durable reprenant le contenu de votre déclaration ainsi que la date et l\'heure de sa transmission. Aucune procédure rendant la rétractation plus difficile que l\'achat ne s\'applique.',
			'es' => 'Cómo desistir — Puede ejercer su derecho de desistimiento mediante el botón de desistimiento en línea («desistir del contrato aquí») disponible en el área de pedidos del sitio durante todo el periodo de desistimiento, o utilizando el modelo de formulario de desistimiento (anexo I, parte B). Tras la confirmación recibirá, sin demora indebida, un acuse de recibo en soporte duradero con el contenido de su declaración y la fecha y hora de su envío. No se aplica ningún procedimiento que dificulte el desistimiento más que la compra.',
			'sv' => 'Så här ångrar du dig — Du kan utöva din ångerrätt med den digitala ångerknappen (”ångra avtalet här”) i webbplatsens orderområde under hela ångerfristen, eller genom att använda standardformuläret för ångerrätt (bilaga I, del B). Efter bekräftelsen får du utan onödigt dröjsmål en bekräftelse på mottagandet på ett varaktigt medium med innehållet i ditt meddelande samt datum och tid för när det skickades. Inget förfarande som gör det svårare att ångra sig än att köpa tillämpas.',
		),
		'privacy' => array(
			'it' => 'Registro delle dichiarazioni di recesso — Quando eserciti il diritto di recesso online, registriamo la tua dichiarazione (nome, contratto identificato, indirizzo email per la conferma), l\'indirizzo IP e la data e ora di trasmissione in un archivio immodificabile, ai fini dell\'adempimento di un obbligo legale (art. 6, par. 1, lett. c GDPR) e per finalità probatorie/di accountability (art. 6, par. 1, lett. f GDPR). Questi dati sono conservati per il periodo necessario a tutelare i diritti delle parti (per impostazione predefinita 10 anni). Per le richieste relative ai tuoi dati puoi contattarci agli estremi indicati in questa informativa.',
			'en' => 'Withdrawal log — When you exercise your right of withdrawal online, we record your statement (name, identified contract, email for the confirmation), your IP address and the date and time of submission in a tamper-evident, append-only log, in order to comply with a legal obligation (Art. 6(1)(c) GDPR) and for evidentiary/accountability purposes (Art. 6(1)(f) GDPR). This data is retained for the period necessary to protect the rights of the parties (10 years by default). For requests regarding your data, contact us using the details in this policy.',
			'de' => 'Protokoll der Widerrufserklärungen — Wenn Sie Ihr Widerrufsrecht online ausüben, speichern wir Ihre Erklärung (Name, bezeichneter Vertrag, E-Mail-Adresse für die Bestätigung), Ihre IP-Adresse sowie Datum und Uhrzeit der Übermittlung in einem manipulationssicheren Protokoll, das nur ergänzt werden kann, zur Erfüllung einer rechtlichen Verpflichtung (Art. 6 Abs. 1 lit. c DSGVO) und zu Nachweis- und Rechenschaftszwecken (Art. 6 Abs. 1 lit. f DSGVO). Diese Daten werden so lange aufbewahrt, wie es zum Schutz der Rechte der Parteien erforderlich ist (standardmäßig 10 Jahre). Für Anfragen zu Ihren Daten kontaktieren Sie uns über die in dieser Erklärung genannten Angaben.',
			'fr' => 'Registre des déclarations de rétractation — Lorsque vous exercez votre droit de rétractation en ligne, nous enregistrons votre déclaration (nom, contrat identifié, adresse e-mail pour la confirmation), votre adresse IP ainsi que la date et l\'heure de transmission dans un journal inviolable à ajout seul, pour respecter une obligation légale (art. 6, par. 1, point c RGPD) et à des fins probatoires et de responsabilité (art. 6, par. 1, point f RGPD). Ces données sont conservées pendant la durée nécessaire à la protection des droits des parties (10 ans par défaut). Pour toute demande relative à vos données, contactez-nous aux coordonnées indiquées dans la présente politique.',
			'es' => 'Registro de las declaraciones de desistimiento — Cuando ejerce su derecho de desistimiento en línea, registramos su declaración (nombre, contrato identificado, correo electrónico para la confirmación), su dirección IP y la fecha y hora de envío en un registro inalterable de solo adición, para cumplir una obligación legal (art. 6.1.c RGPD) y con fines probatorios y de responsabilidad proactiva (art. 6.1.f RGPD). Estos datos se conservan durante el tiempo necesario para proteger los derechos de las partes (10 años por defecto). Para cualquier solicitud sobre sus datos, contáctenos mediante los datos indicados en esta política.',
			'sv' => 'Logg över ångermeddelanden — När du utövar din ångerrätt online registrerar vi ditt meddelande (namn, identifierat avtal, e-postadress för bekräftelsen), din IP-adress samt datum och tid för inskickandet i en manipuleringsskyddad logg där endast nya poster kan läggas till, för att fullgöra en rättslig förpliktelse (artikel 6.1 c GDPR) och för bevis- och ansvarsskyldighetsändamål (artikel 6.1 f GDPR). Uppgifterna sparas så länge det behövs för att skydda parternas rättigheter (som standard 10 år). För frågor om dina uppgifter kontaktar du oss via uppgifterna i denna policy.',
		),
		'consent_privacy' => array(
			'it' => 'Prova del consenso alle esenzioni dal recesso — Per i prodotti o servizi per cui la legge esclude il diritto di recesso solo previo tuo consenso espresso (contenuti digitali ad accesso immediato; servizi eseguiti immediatamente), al momento dell\'ordine registriamo il testo del consenso e della presa d\'atto che hai accettato, con data e ora e — salvo tua disattivazione — l\'indirizzo IP, al solo fine di poter dimostrare la validità dell\'esenzione e di esercitare o difendere un diritto in sede giudiziaria. La base giuridica è il legittimo interesse (art. 6, par. 1, lett. f GDPR; cfr. art. 17, par. 3, lett. e GDPR). Conserviamo questi dati per il periodo di prescrizione applicabile (per impostazione predefinita 10 anni), trascorso il quale l\'indirizzo IP viene cancellato/anonimizzato. Puoi opporti al trattamento (art. 21 GDPR), compatibilmente con l\'accertamento o la difesa di un diritto. Questo consenso ai sensi del Codice del Consumo è distinto da un eventuale consenso al trattamento dei dati ai sensi del GDPR.',
			'en' => 'Evidence of withdrawal-exemption consent — For products or services where the law removes the right of withdrawal only with your prior express consent (digital content with immediate access; services performed immediately), at order time we record the exact consent + acknowledgement wording you accepted, with the date and time and — unless you have turned it off — your IP address, for the sole purpose of being able to prove the exemption is valid and to establish, exercise or defend a legal claim. The legal basis is legitimate interest (Art. 6(1)(f) GDPR; see Art. 17(3)(e) GDPR). We keep this data for the applicable limitation period (10 years by default), after which the IP address is deleted/anonymised. You may object to the processing (Art. 21 GDPR), subject to the establishment or defence of legal claims. This consent under consumer law is distinct from any consent to data processing under the GDPR.',
			'de' => 'Nachweis der Zustimmung zu Widerrufsausnahmen — Bei Produkten oder Leistungen, bei denen das Gesetz das Widerrufsrecht nur mit Ihrer vorherigen ausdrücklichen Zustimmung entfallen lässt (digitale Inhalte mit sofortigem Zugang; sofort erbrachte Dienstleistungen), speichern wir bei der Bestellung den genauen Wortlaut der Zustimmung und Kenntnisnahme, die Sie akzeptiert haben, mit Datum und Uhrzeit und — sofern Sie dies nicht abgeschaltet haben — Ihrer IP-Adresse, allein um die Wirksamkeit der Ausnahme nachweisen und Rechtsansprüche geltend machen oder verteidigen zu können. Rechtsgrundlage ist das berechtigte Interesse (Art. 6 Abs. 1 lit. f DSGVO; vgl. Art. 17 Abs. 3 lit. e DSGVO). Wir speichern diese Daten für die geltende Verjährungsfrist (standardmäßig 10 Jahre); danach wird die IP-Adresse gelöscht bzw. anonymisiert. Sie können der Verarbeitung widersprechen (Art. 21 DSGVO), vorbehaltlich der Geltendmachung oder Verteidigung von Rechtsansprüchen. Diese verbraucherrechtliche Zustimmung ist von einer etwaigen datenschutzrechtlichen Einwilligung nach der DSGVO zu unterscheiden.',
			'fr' => 'Preuve du consentement aux exceptions au droit de rétractation — Pour les produits ou services pour lesquels la loi n\'écarte le droit de rétractation qu\'avec votre consentement exprès préalable (contenus numériques à accès immédiat ; services exécutés immédiatement), nous enregistrons lors de la commande le libellé exact du consentement et de la reconnaissance que vous avez acceptés, avec la date et l\'heure et — sauf si vous l\'avez désactivé — votre adresse IP, dans le seul but de pouvoir prouver la validité de l\'exception et de constater, exercer ou défendre un droit en justice. La base juridique est l\'intérêt légitime (art. 6, par. 1, point f RGPD ; voir art. 17, par. 3, point e RGPD). Nous conservons ces données pendant la durée de prescription applicable (10 ans par défaut), après quoi l\'adresse IP est supprimée ou anonymisée. Vous pouvez vous opposer au traitement (art. 21 RGPD), sous réserve de la constatation, de l\'exercice ou de la défense de droits en justice. Ce consentement au titre du droit de la consommation est distinct d\'un éventuel consentement au traitement des données au titre du RGPD.',
			'es' => 'Prueba del consentimiento a las excepciones al desistimiento — Para los productos o servicios respecto de los cuales la ley excluye el derecho de desistimiento solo con su consentimiento expreso previo (contenidos digitales con acceso inmediato; servicios ejecutados de inmediato), al hacer el pedido registramos el texto exacto del consentimiento y del reconocimiento que ha aceptado, con la fecha y hora y —salvo que lo haya desactivado— su dirección IP, con el único fin de poder demostrar la validez de la excepción y de formular, ejercer o defender reclamaciones. La base jurídica es el interés legítimo (art. 6.1.f RGPD; véase el art. 17.3.e RGPD). Conservamos estos datos durante el plazo de prescripción aplicable (10 años por defecto), tras el cual la dirección IP se elimina o anonimiza. Puede oponerse al tratamiento (art. 21 RGPD), sin perjuicio de la formulación, el ejercicio o la defensa de reclamaciones. Este consentimiento conforme al derecho de consumo es distinto de un eventual consentimiento al tratamiento de datos conforme al RGPD.',
			'sv' => 'Bevis för samtycke till undantag från ångerrätten — För produkter eller tjänster där lagen endast undantar ångerrätten med ditt uttryckliga samtycke i förväg (digitalt innehåll med omedelbar åtkomst; tjänster som utförs omedelbart) sparar vi vid beställningen den exakta ordalydelsen av det samtycke och den bekräftelse du godkände, med datum och tid och — om du inte stängt av det — din IP-adress, enbart för att kunna visa att undantaget är giltigt och för att kunna fastställa, göra gällande eller försvara rättsliga anspråk. Rättslig grund är berättigat intresse (artikel 6.1 f GDPR; se artikel 17.3 e GDPR). Vi sparar uppgifterna under den tillämpliga preskriptionstiden (som standard 10 år), varefter IP-adressen raderas eller anonymiseras. Du kan invända mot behandlingen (artikel 21 GDPR), med förbehåll för fastställande, utövande eller försvar av rättsliga anspråk. Detta samtycke enligt konsumenträtten är skilt från ett eventuellt samtycke till databehandling enligt GDPR.',
		),
	);

	/**
	 * Disclaimer appended to every clause.
	 *
	 * @var array<string,string>
	 */
	private const DISCLAIMER = array(
		'it' => 'Nota: testo di esempio, da far revisionare dal proprio consulente legale e adattare alla propria attività.',
		'en' => 'Note: sample text — have it reviewed by your own legal counsel and adapt it to your business.',
		'de' => 'Hinweis: Mustertext — lassen Sie ihn von Ihrer eigenen Rechtsberatung prüfen und an Ihr Unternehmen anpassen.',
		'fr' => 'Remarque : texte d\'exemple — faites-le relire par votre propre conseil juridique et adaptez-le à votre activité.',
		'es' => 'Nota: texto de ejemplo — haga que lo revise su propio asesor jurídico y adáptelo a su actividad.',
		'sv' => 'Observera: exempeltext — låt din egen juridiska rådgivare granska den och anpassa den till din verksamhet.',
	);

	/**
	 * Get a clause.
	 *
	 * @param string $type 'precontractual'|'terms'|'privacy'|'consent_privacy'.
	 * @param string $lang Language code.
	 * @return string
	 */
	public static function get( string $type, string $lang ): string {
		$lang = strtolower( substr( $lang, 0, 2 ) );
		if ( ! isset( self::CLAUSES[ $type ] ) ) {
			return '';
		}

		// A merchant override (Settings -> Legal clauses) is the merchant's own,
		// reviewed wording: return it verbatim, WITHOUT the "sample text" disclaimer
		// or the [EN] prefix. Still filterable for developers.
		$override = self::override( $type, $lang );
		if ( '' !== $override ) {
			return (string) apply_filters( 'webwakeupwdb_clause_text', $override, $type, $lang );
		}

		$set       = self::CLAUSES[ $type ];
		$text      = self::with_days( $set[ $lang ] ?? $set['en'] );

		/**
		 * Filter a ready-to-paste legal clause body before the sample-text
		 * disclaimer is appended. Lets a site replace the default wording with its
		 * own — applies to both the Compliance admin page and the [webwakeupwdb_info]
		 * shortcode output.
		 *
		 * @since 1.2.1
		 * @param string $text The clause body (without the trailing disclaimer).
		 * @param string $type Clause type: precontractual, terms, privacy or consent_privacy.
		 * @param string $lang Two-letter language code.
		 */
		$text      = (string) apply_filters( 'webwakeupwdb_clause_text', $text, $type, $lang );

		$review = self::DISCLAIMER[ $lang ] ?? self::DISCLAIMER['en'];
		return $text . "\n\n" . $review;
	}

	/**
	 * Fill the `{days}` token with the store's configured withdrawal period (never below
	 * the statutory 14), so a longer voluntary period is stated consistently.
	 *
	 * @param string $text Clause text.
	 * @return string
	 */
	private static function with_days( string $text ): string {
		$days = max( 14, (int) ( \WebWakeUpWdb\WithdrawalButton\Core\Settings::main()['withdrawal_window_days'] ?? 14 ) );
		return str_replace( '{days}', (string) $days, $text );
	}

	/**
	 * Clause types.
	 *
	 * @return string[]
	 */
	public static function types(): array {
		return array_keys( self::CLAUSES );
	}

	/**
	 * Merchant override for a clause, or '' when none is saved.
	 *
	 * @param string $type Clause type (a known CLAUSES key).
	 * @param string $lang Two-letter language code.
	 * @return string
	 */
	private static function override( string $type, string $lang ): string {
		$all = get_option( self::OPTION, array() );
		if ( is_array( $all ) && isset( $all[ $type ][ $lang ] ) ) {
			return trim( (string) $all[ $type ][ $lang ] );
		}
		return '';
	}

	/**
	 * Whether a merchant override is saved for a clause (used for admin badges).
	 *
	 * @param string $type Clause type.
	 * @param string $lang Language code (normalised to two letters).
	 * @return bool
	 */
	public static function has_override( string $type, string $lang ): bool {
		return '' !== self::override( $type, strtolower( substr( $lang, 0, 2 ) ) );
	}

	/**
	 * The built-in sample clause body for a type+lang, ALWAYS ignoring any merchant
	 * override and without the trailing disclaimer. Used to show "the default" in
	 * the admin so a merchant can copy it as a starting point.
	 *
	 * @param string $type Clause type.
	 * @param string $lang Language code.
	 * @return string
	 */
	public static function default_text( string $type, string $lang ): string {
		$lang = strtolower( substr( $lang, 0, 2 ) );
		if ( ! isset( self::CLAUSES[ $type ] ) ) {
			return '';
		}
		$set = self::CLAUSES[ $type ];
		return self::with_days( $set[ $lang ] ?? $set['en'] );
	}
}
