<?php
/**
 * What a Signal keeps from the file.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * What a Signal's value holds, per kind (Rule catalogue, ADR 0019). None of
 * them is a prompt or other free text from the file.
 */
enum StoredValue: string {

	/**
	 * The Digital Source Type value as written in the file.
	 */
	case SourceType = 'source_type';

	/**
	 * Whether an AIGC label states generated content or is uncertain, never
	 * the codes and numbers in it.
	 */
	case LabelStatement = 'label_statement';

	/**
	 * Only the name of the field or PNG keyword, never its text.
	 */
	case FieldName = 'field_name';

	/**
	 * The name of the field and, when it states the AI system, the names of
	 * the plugin's list found in it, never its text.
	 */
	case FieldNameAndTool = 'field_name_and_tool';

	/**
	 * The value of the software field that names a Known generator.
	 */
	case Software = 'software';

	/**
	 * The field's name and the name or phrase of the plugin's lists that
	 * matched, never the text around it.
	 */
	case Mention = 'mention';

	/**
	 * The model type and level of human oversight a C2PA AI disclosure
	 * states, or only that it is present.
	 */
	case DisclosureSummary = 'disclosure_summary';

	/**
	 * The name of a Declared watermark's algorithm, when the manifest gives
	 * one, never the watermark's value.
	 */
	case WatermarkAlgorithm = 'watermark_algorithm';
}
