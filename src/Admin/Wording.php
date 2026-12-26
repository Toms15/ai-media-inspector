<?php
/**
 * Translated admin wording of the domain vocabularies.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Admin;

use Imprinta\Detection\ImageFormat;
use Imprinta\Domain\AigcLabel;
use Imprinta\Domain\Confidence;
use Imprinta\Domain\Container;
use Imprinta\Domain\DetectionResult;
use Imprinta\Domain\C2paPresence;
use Imprinta\Domain\EffectiveStatus;
use Imprinta\Domain\InformationReason;
use Imprinta\Domain\ManualChoice;
use Imprinta\Domain\ProvenanceDeclaration;
use Imprinta\Domain\ProvenanceFilter;
use Imprinta\Domain\ScanScope;
use Imprinta\Domain\ScanState;
use Imprinta\Domain\Scope;
use Imprinta\Domain\Signal;
use Imprinta\Domain\SignalKind;
use Imprinta\Domain\SignatureState;
use Imprinta\Domain\Status;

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
			EffectiveStatus::Generated   => __( 'Generated with AI', 'imprinta-ai-image-provenance' ),
			EffectiveStatus::Edited      => __( 'Edited with AI', 'imprinta-ai-image-provenance' ),
			EffectiveStatus::Review      => __( 'Needs review', 'imprinta-ai-image-provenance' ),
			EffectiveStatus::NoMarker    => __( 'No marker found', 'imprinta-ai-image-provenance' ),
			EffectiveStatus::Unsupported => __( 'Unsupported format', 'imprinta-ai-image-provenance' ),
			EffectiveStatus::Error       => __( 'Analysis error', 'imprinta-ai-image-provenance' ),
			EffectiveStatus::NotScanned  => __( 'Not analysed yet', 'imprinta-ai-image-provenance' ),
			EffectiveStatus::NotAi       => __( 'Not AI (declared by a person)', 'imprinta-ai-image-provenance' ),
			EffectiveStatus::Provisional => __( 'Provisional: only a processed version analysed', 'imprinta-ai-image-provenance' ),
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
			ManualChoice::Auto      => __( 'Automatic (use the analysis)', 'imprinta-ai-image-provenance' ),
			ManualChoice::Generated => __( 'Generated with AI', 'imprinta-ai-image-provenance' ),
			ManualChoice::Edited    => __( 'Edited with AI', 'imprinta-ai-image-provenance' ),
			ManualChoice::NotAi     => __( 'Not AI', 'imprinta-ai-image-provenance' ),
		};
	}

	/**
	 * Label of a Signal kind.
	 *
	 * @param SignalKind $kind Signal kind.
	 */
	public static function kind( SignalKind $kind ): string {
		return match ( $kind ) {
			SignalKind::DigitalSourceType    => __( 'Digital Source Type', 'imprinta-ai-image-provenance' ),
			SignalKind::AigcLabel            => __( 'AIGC label', 'imprinta-ai-image-provenance' ),
			SignalKind::GenerationParameters => __( 'Generation parameters', 'imprinta-ai-image-provenance' ),
			SignalKind::KnownGenerator       => __( 'Known generator name', 'imprinta-ai-image-provenance' ),
			SignalKind::AiMention            => __( 'AI mention in free text', 'imprinta-ai-image-provenance' ),
			SignalKind::IptcAiField          => __( 'IPTC AI field', 'imprinta-ai-image-provenance' ),
			SignalKind::IptcAiInformation    => __( 'IPTC AI field (information only)', 'imprinta-ai-image-provenance' ),
			SignalKind::AiDisclosure         => __( 'C2PA AI disclosure (information only)', 'imprinta-ai-image-provenance' ),
			SignalKind::DeclaredWatermark    => __( 'Watermark declared in the Content Credentials (information only)', 'imprinta-ai-image-provenance' ),
		};
	}

	/**
	 * Label of a Confidence.
	 *
	 * @param Confidence $confidence Confidence.
	 */
	public static function confidence( Confidence $confidence ): string {
		return match ( $confidence ) {
			Confidence::High   => __( 'High', 'imprinta-ai-image-provenance' ),
			Confidence::Medium => __( 'Medium', 'imprinta-ai-image-provenance' ),
			Confidence::Low    => __( 'Low', 'imprinta-ai-image-provenance' ),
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
			Container::C2pa        => __( 'C2PA manifest', 'imprinta-ai-image-provenance' ),
			Container::PngText     => __( 'PNG text chunk', 'imprinta-ai-image-provenance' ),
			Container::PngProperty => __( 'PNG property chunk', 'imprinta-ai-image-provenance' ),
			Container::JpegComment => __( 'JPEG comment', 'imprinta-ai-image-provenance' ),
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
			Scope::Active      => __( 'This file', 'imprinta-ai-image-provenance' ),
			Scope::ParentOf    => __( 'Ingredient: the file is an edit of it', 'imprinta-ai-image-provenance' ),
			Scope::ComponentOf => __( 'Ingredient: placed into the file', 'imprinta-ai-image-provenance' ),
			Scope::Ingredient  => __( 'Ingredient: relationship unknown', 'imprinta-ai-image-provenance' ),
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
			__( '%1$s · %2$s · %3$s', 'imprinta-ai-image-provenance' ),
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
				? __( 'States generated or synthesised content', 'imprinta-ai-image-provenance' )
				: __( 'Does not state generated content with certainty, or cannot be read', 'imprinta-ai-image-provenance' );
		}

		if ( SignalKind::DeclaredWatermark === $signal->kind && '' === $signal->value ) {
			return __( 'Algorithm not named', 'imprinta-ai-image-provenance' );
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
				? __( 'Present (provenance information, not a sign of AI by itself)', 'imprinta-ai-image-provenance' )
				: __( 'Present, not readable', 'imprinta-ai-image-provenance' ),
			C2paPresence::RemoteReference => __( 'Reference to a remote manifest, not retrieved or verified', 'imprinta-ai-image-provenance' ),
			C2paPresence::None            => __( 'None found', 'imprinta-ai-image-provenance' ),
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
			ProvenanceDeclaration::DeclaresAi    => __( 'Declares AI', 'imprinta-ai-image-provenance' ),
			ProvenanceDeclaration::AsksForReview => __( 'Present, does not clearly declare AI', 'imprinta-ai-image-provenance' ),
			ProvenanceDeclaration::Present       => __( 'Present, does not declare AI', 'imprinta-ai-image-provenance' ),
			ProvenanceDeclaration::Disclosure    => __( 'Present, with an AI disclosure (information only: the plugin does not use it to set the detected status)', 'imprinta-ai-image-provenance' ),
			ProvenanceDeclaration::Unreadable    => __( 'Present, not readable: whether it declares AI is not known', 'imprinta-ai-image-provenance' ),
			ProvenanceDeclaration::Remote        => __( 'Present as a reference to a remote manifest, not retrieved: whether it declares AI is not known', 'imprinta-ai-image-provenance' ),
			ProvenanceDeclaration::Absent        => __( 'None found', 'imprinta-ai-image-provenance' ),
			ProvenanceDeclaration::Unknown       => __( 'Not known: the original file was not read in full', 'imprinta-ai-image-provenance' ),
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
			InformationReason::InformationOnly  => __( 'Never used to set the detected status', 'imprinta-ai-image-provenance' ),
			InformationReason::NotAMarker       => __( 'This value is not an AI marker', 'imprinta-ai-image-provenance' ),
			InformationReason::InvalidSignature => __( 'Not counted: the signature of the C2PA manifest is invalid', 'imprinta-ai-image-provenance' ),
			/* translators: %s: detected status, such as "Generated with AI". */
			InformationReason::Conflict         => sprintf( __( 'Conflicts with the detected status: %s', 'imprinta-ai-image-provenance' ), self::detected( $detected ) ),
		};
	}

	/**
	 * Label of a Signature state.
	 *
	 * @param SignatureState $state Signature state.
	 */
	public static function signature( SignatureState $state ): string {
		return match ( $state ) {
			SignatureState::Unsigned    => __( 'No signature', 'imprinta-ai-image-provenance' ),
			SignatureState::NotVerified => __( 'Not verified', 'imprinta-ai-image-provenance' ),
			SignatureState::Valid       => __( 'Valid', 'imprinta-ai-image-provenance' ),
			SignatureState::Untrusted   => __( 'Valid, issuer not verified', 'imprinta-ai-image-provenance' ),
			SignatureState::Invalid     => __( 'Invalid', 'imprinta-ai-image-provenance' ),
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
			ProvenanceFilter::IptcAndC2pa  => __( 'IPTC and C2PA', 'imprinta-ai-image-provenance' ),
			ProvenanceFilter::IptcOnly     => __( 'IPTC only', 'imprinta-ai-image-provenance' ),
			ProvenanceFilter::C2paOnly     => __( 'C2PA only', 'imprinta-ai-image-provenance' ),
			ProvenanceFilter::Neither      => __( 'Neither IPTC nor C2PA', 'imprinta-ai-image-provenance' ),
			ProvenanceFilter::C2paOnline   => __( 'C2PA online only', 'imprinta-ai-image-provenance' ),
			ProvenanceFilter::EarlierRules => __( 'To analyse again', 'imprinta-ai-image-provenance' ),
		};
	}

	/**
	 * Label of a Library scan scope, as a radio option.
	 *
	 * @param ScanScope $scope Scope.
	 */
	public static function scan_scope( ScanScope $scope ): string {
		return match ( $scope ) {
			ScanScope::Pending      => __( 'Images not analysed yet, or changed since their analysis (recommended)', 'imprinta-ai-image-provenance' ),
			ScanScope::Errors       => __( 'Only images whose analysis ended with an error', 'imprinta-ai-image-provenance' ),
			ScanScope::EarlierRules => __( 'Only images analysed with earlier detection rules', 'imprinta-ai-image-provenance' ),
			ScanScope::All          => __( 'All images, including those already analysed', 'imprinta-ai-image-provenance' ),
		};
	}

	/**
	 * Label of a Library scan state.
	 *
	 * @param ScanState $state State.
	 */
	public static function scan_state( ScanState $state ): string {
		return match ( $state ) {
			ScanState::Running   => __( 'Running', 'imprinta-ai-image-provenance' ),
			ScanState::Paused    => __( 'Paused', 'imprinta-ai-image-provenance' ),
			ScanState::Cancelled => __( 'Cancelled', 'imprinta-ai-image-provenance' ),
			ScanState::Completed => __( 'Complete', 'imprinta-ai-image-provenance' ),
		};
	}
}
