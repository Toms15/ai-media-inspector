<?php
/**
 * Translated admin wording of the domain vocabularies.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Admin;

use AiMediaInspector\Detection\ImageFormat;
use AiMediaInspector\Domain\AigcLabel;
use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\EffectiveStatus;
use AiMediaInspector\Domain\InformationReason;
use AiMediaInspector\Domain\ManualChoice;
use AiMediaInspector\Domain\ProvenanceDeclaration;
use AiMediaInspector\Domain\ProvenanceFilter;
use AiMediaInspector\Domain\ScanScope;
use AiMediaInspector\Domain\ScanState;
use AiMediaInspector\Domain\Scope;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * The words the admin shows for each value. Not the frontend Label (GLOSSARY.md), which Frontend\Label renders. No automatic status ever reads
 * "not AI": only the Manual choice `not_ai` does (GLOSSARY.md).
 */
final class Wording {

	/**
	 * Label of an Effective status.
	 *
	 * @param EffectiveStatus $status Effective status.
	 */
	public static function effective( EffectiveStatus $status ): string {
		return match ( $status ) {
			EffectiveStatus::Generated   => __( 'Generated with AI', 'ai-media-inspector' ),
			EffectiveStatus::Edited      => __( 'Edited with AI', 'ai-media-inspector' ),
			EffectiveStatus::Review      => __( 'Needs review', 'ai-media-inspector' ),
			EffectiveStatus::NoMarker    => __( 'No marker found', 'ai-media-inspector' ),
			EffectiveStatus::Unsupported => __( 'Unsupported format', 'ai-media-inspector' ),
			EffectiveStatus::Error       => __( 'Analysis error', 'ai-media-inspector' ),
			EffectiveStatus::NotScanned  => __( 'Not analysed yet', 'ai-media-inspector' ),
			EffectiveStatus::NotAi       => __( 'Not AI (declared by a person)', 'ai-media-inspector' ),
			EffectiveStatus::Provisional => __( 'Provisional: only a processed version analysed', 'ai-media-inspector' ),
		};
	}

	/**
	 * Label of a Detected status.
	 *
	 * @param Status $status Detected status.
	 */
	public static function detected( Status $status ): string {
		return self::effective( EffectiveStatus::from( $status->value ) );
	}

	/**
	 * Label of a Manual choice, as an option of the select.
	 *
	 * @param ManualChoice $choice Manual choice.
	 */
	public static function choice( ManualChoice $choice ): string {
		return match ( $choice ) {
			ManualChoice::Auto      => __( 'Automatic (use the analysis)', 'ai-media-inspector' ),
			ManualChoice::Generated => __( 'Generated with AI', 'ai-media-inspector' ),
			ManualChoice::Edited    => __( 'Edited with AI', 'ai-media-inspector' ),
			ManualChoice::NotAi     => __( 'Not AI', 'ai-media-inspector' ),
		};
	}

	/**
	 * Label of a Signal kind.
	 *
	 * @param SignalKind $kind Signal kind.
	 */
	public static function kind( SignalKind $kind ): string {
		return match ( $kind ) {
			SignalKind::DigitalSourceType    => __( 'Digital Source Type', 'ai-media-inspector' ),
			SignalKind::AigcLabel            => __( 'AIGC label', 'ai-media-inspector' ),
			SignalKind::GenerationParameters => __( 'Generation parameters', 'ai-media-inspector' ),
			SignalKind::KnownGenerator       => __( 'Known generator name', 'ai-media-inspector' ),
			SignalKind::AiMention            => __( 'AI mention in free text', 'ai-media-inspector' ),
			SignalKind::IptcAiField          => __( 'IPTC AI field', 'ai-media-inspector' ),
			SignalKind::IptcAiInformation    => __( 'IPTC AI field (information only)', 'ai-media-inspector' ),
			SignalKind::AiDisclosure         => __( 'C2PA AI disclosure (information only)', 'ai-media-inspector' ),
			SignalKind::DeclaredWatermark    => __( 'Watermark declared in the Content Credentials (information only)', 'ai-media-inspector' ),
		};
	}

	/**
	 * Label of a Confidence.
	 *
	 * @param Confidence $confidence Confidence.
	 */
	public static function confidence( Confidence $confidence ): string {
		return match ( $confidence ) {
			Confidence::High   => __( 'High', 'ai-media-inspector' ),
			Confidence::Medium => __( 'Medium', 'ai-media-inspector' ),
			Confidence::Low    => __( 'Low', 'ai-media-inspector' ),
		};
	}

	/**
	 * Label of a Container.
	 *
	 * @param Container $container Container.
	 */
	public static function container( Container $container ): string {
		return match ( $container ) {
			Container::Xmp         => 'XMP',
			Container::Exif        => 'EXIF',
			Container::Iptc        => 'IPTC',
			Container::C2pa        => __( 'C2PA manifest', 'ai-media-inspector' ),
			Container::PngText     => __( 'PNG text chunk', 'ai-media-inspector' ),
			Container::PngProperty => __( 'PNG property chunk', 'ai-media-inspector' ),
			Container::JpegComment => __( 'JPEG comment', 'ai-media-inspector' ),
		};
	}

	/**
	 * Name of an image format the detector reads.
	 *
	 * @param ImageFormat $format Image format.
	 */
	public static function format( ImageFormat $format ): string {
		return match ( $format ) {
			ImageFormat::Jpeg => 'JPEG',
			ImageFormat::Png  => 'PNG',
			ImageFormat::Webp => 'WebP',
			ImageFormat::Avif => 'AVIF',
			ImageFormat::Heif => 'HEIC/HEIF',
		};
	}

	/**
	 * Label of a Signal's Scope.
	 *
	 * @param Scope $scope Scope.
	 */
	public static function scope( Scope $scope ): string {
		return match ( $scope ) {
			Scope::Active      => __( 'This file', 'ai-media-inspector' ),
			Scope::ParentOf    => __( 'Ingredient: the file is an edit of it', 'ai-media-inspector' ),
			Scope::ComponentOf => __( 'Ingredient: placed into the file', 'ai-media-inspector' ),
			Scope::Ingredient  => __( 'Ingredient: relationship unknown', 'ai-media-inspector' ),
		};
	}

	/**
	 * The meta line of a Signal in the technical details: container,
	 * confidence and scope.
	 *
	 * @param Signal $signal Signal.
	 */
	public static function signal_meta( Signal $signal ): string {
		return sprintf(
			/* translators: 1: container (XMP, EXIF…), 2: confidence, 3: scope (this file or an ingredient). */
			__( '%1$s · %2$s · %3$s', 'ai-media-inspector' ),
			self::container( $signal->container ),
			self::confidence( $signal->confidence ),
			self::scope( $signal->scope )
		);
	}

	/**
	 * A Signal without what it found, which may be text of the file: kind,
	 * container and scope.
	 *
	 * @param Signal $signal Signal.
	 */
	public static function signal_source( Signal $signal ): string {
		return implode( ' · ', array( self::kind( $signal->kind ), self::container( $signal->container ), self::scope( $signal->scope ) ) );
	}

	/**
	 * What a Signal found, as the technical details show it: its value, after
	 * the name of the free-text field when it has one; for an AIGC label, what
	 * it says in words, and for a Declared watermark without an algorithm, that.
	 *
	 * @param Signal $signal Signal.
	 */
	public static function signal_value( Signal $signal ): string {
		if ( SignalKind::AigcLabel === $signal->kind ) {
			return AigcLabel::Generated->value === $signal->value
				? __( 'States generated or synthesised content', 'ai-media-inspector' )
				: __( 'Does not state generated content with certainty, or cannot be read', 'ai-media-inspector' );
		}

		if ( SignalKind::DeclaredWatermark === $signal->kind && '' === $signal->value ) {
			return __( 'Algorithm not named', 'ai-media-inspector' );
		}

		return null === $signal->field ? $signal->value : $signal->field . ': ' . $signal->value;
	}

	/**
	 * Label of a file's C2PA presence. An unreadable store is never shown as
	 * absent, and a Remote manifest reference never as read (ADR 0010).
	 *
	 * @param DetectionResult $result Detection result.
	 */
	public static function c2pa( DetectionResult $result ): string {
		return match ( $result->c2pa_presence ) {
			C2paPresence::Embedded        => $result->c2pa_readable
				? __( 'Present (provenance information, not a sign of AI by itself)', 'ai-media-inspector' )
				: __( 'Present, not readable', 'ai-media-inspector' ),
			C2paPresence::RemoteReference => __( 'Reference to a remote manifest, not retrieved or verified', 'ai-media-inspector' ),
			C2paPresence::None            => __( 'None found', 'ai-media-inspector' ),
		};
	}

	/**
	 * What IPTC or C2PA contributes: declares AI, present without declaring
	 * it, or absent, always in words (ADR 0017).
	 *
	 * @param ProvenanceDeclaration $declaration What the standard says.
	 */
	public static function declaration( ProvenanceDeclaration $declaration ): string {
		return match ( $declaration ) {
			ProvenanceDeclaration::DeclaresAi    => __( 'Declares AI', 'ai-media-inspector' ),
			ProvenanceDeclaration::AsksForReview => __( 'Present, does not clearly declare AI', 'ai-media-inspector' ),
			ProvenanceDeclaration::Present       => __( 'Present, does not declare AI', 'ai-media-inspector' ),
			ProvenanceDeclaration::Disclosure    => __( 'Present, with an AI disclosure (information only: the plugin does not use it to set the detected status)', 'ai-media-inspector' ),
			ProvenanceDeclaration::Unreadable    => __( 'Present, not readable: whether it declares AI is not known', 'ai-media-inspector' ),
			ProvenanceDeclaration::Remote        => __( 'Present as a reference to a remote manifest, not retrieved: whether it declares AI is not known', 'ai-media-inspector' ),
			ProvenanceDeclaration::Absent        => __( 'None found', 'ai-media-inspector' ),
			ProvenanceDeclaration::Unknown       => __( 'Not known: the original file was not read in full', 'ai-media-inspector' ),
		};
	}

	/**
	 * Why a Signal is under "Other information". It names the Detected
	 * status, which a Manual choice does not change.
	 *
	 * @param InformationReason $reason   Reason.
	 * @param Status            $detected Detected status.
	 */
	public static function information_reason( InformationReason $reason, Status $detected ): string {
		return match ( $reason ) {
			InformationReason::InformationOnly  => __( 'Never used to set the detected status', 'ai-media-inspector' ),
			InformationReason::NotAMarker       => __( 'This value is not an AI marker', 'ai-media-inspector' ),
			InformationReason::InvalidSignature => __( 'Not counted: the signature of the C2PA manifest is invalid', 'ai-media-inspector' ),
			/* translators: %s: detected status, such as "Generated with AI". */
			InformationReason::Conflict         => sprintf( __( 'Conflicts with the detected status: %s', 'ai-media-inspector' ), self::detected( $detected ) ),
		};
	}

	/**
	 * Label of a Signature state.
	 *
	 * @param SignatureState $state Signature state.
	 */
	public static function signature( SignatureState $state ): string {
		return match ( $state ) {
			SignatureState::Unsigned    => __( 'No signature', 'ai-media-inspector' ),
			SignatureState::NotVerified => __( 'Not verified', 'ai-media-inspector' ),
			SignatureState::Valid       => __( 'Valid', 'ai-media-inspector' ),
			SignatureState::Untrusted   => __( 'Valid, issuer not verified', 'ai-media-inspector' ),
			SignatureState::Invalid     => __( 'Invalid', 'ai-media-inspector' ),
		};
	}

	/**
	 * Label of a provenance count or filter entry: which metadata is there,
	 * never that it declares AI (ADR 0017).
	 *
	 * @param ProvenanceFilter $filter Entry.
	 */
	public static function provenance( ProvenanceFilter $filter ): string {
		return match ( $filter ) {
			ProvenanceFilter::IptcAndC2pa  => __( 'IPTC and C2PA', 'ai-media-inspector' ),
			ProvenanceFilter::IptcOnly     => __( 'IPTC only', 'ai-media-inspector' ),
			ProvenanceFilter::C2paOnly     => __( 'C2PA only', 'ai-media-inspector' ),
			ProvenanceFilter::Neither      => __( 'Neither IPTC nor C2PA', 'ai-media-inspector' ),
			ProvenanceFilter::C2paOnline   => __( 'C2PA online only', 'ai-media-inspector' ),
			ProvenanceFilter::EarlierRules => __( 'To analyse again', 'ai-media-inspector' ),
		};
	}

	/**
	 * Label of a Library scan scope, as a radio option.
	 *
	 * @param ScanScope $scope Scope.
	 */
	public static function scan_scope( ScanScope $scope ): string {
		return match ( $scope ) {
			ScanScope::Pending      => __( 'Images not analysed yet, or changed since their analysis (recommended)', 'ai-media-inspector' ),
			ScanScope::Errors       => __( 'Only images whose analysis ended with an error', 'ai-media-inspector' ),
			ScanScope::EarlierRules => __( 'Only images analysed with earlier detection rules', 'ai-media-inspector' ),
			ScanScope::All          => __( 'All images, including those already analysed', 'ai-media-inspector' ),
		};
	}

	/**
	 * Label of a Library scan state.
	 *
	 * @param ScanState $state State.
	 */
	public static function scan_state( ScanState $state ): string {
		return match ( $state ) {
			ScanState::Running   => __( 'Running', 'ai-media-inspector' ),
			ScanState::Paused    => __( 'Paused', 'ai-media-inspector' ),
			ScanState::Cancelled => __( 'Cancelled', 'ai-media-inspector' ),
			ScanState::Completed => __( 'Complete', 'ai-media-inspector' ),
		};
	}
}
