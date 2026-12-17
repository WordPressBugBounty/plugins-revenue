<?php

namespace Revenue\Includes\Extensions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A `Mix_Match_Rule` that prices and gifts section by section instead of off one global ladder.
 */
interface Mix_Match_Section_Pricing {

	/**
	 * The floor or ceiling of a mix, summed over the sections.
	 *
	 * @param array  $sections Normalized sections.
	 * @param string $basis    Pricing basis.
	 * @param bool   $per_line Whether row-level discounts apply.
	 * @param string $edge     'min' for the floor, 'max' for the ceiling.
	 * @return array{regular: float, offered: float, tax_ids: int[]}
	 */
	public function section_leg( array $sections, $basis, $per_line, $edge ): array;

	/**
	 * The offered total of a resolved selection, each section at its own discount.
	 *
	 * @param array  $selected Resolved selection.
	 * @param array  $sections View model sections.
	 * @param string $based_on Rule unit.
	 * @return float
	 */
	public function selection_total( array $selected, array $sections, string $based_on ): float;

	/**
	 * The gift rows every filled section has earned.
	 *
	 * @param array              $view_model         View model.
	 * @param array<string, int> $key_quantities     Items picked per pool key.
	 * @param array              $section_quantities Stamped values per section ID in the rule unit, empty when not stamped.
	 * @param string             $based_on           Rule unit.
	 * @return array<int, array<string, mixed>>
	 */
	public function earned_gifts( array $view_model, array $key_quantities, array $section_quantities, string $based_on ): array;
}
