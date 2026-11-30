<?php
/**
 * Check line breaks in boolean expressions without changing their meaning.
 *
 * @package AnyapeCodingStandard
 */

namespace AnyapeCodingStandard\Sniffs\Formatting;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;
use AnyapeCodingStandard\Helpers;

require_once dirname( __DIR__, 2 ) . '/Helpers.php';

/** Report misplaced operators, split assignments, and nested condition groups. */
final class BooleanLayoutSniff implements Sniff {
	/**
	 * Inspect each PHP file once.
	 *
	 * @return array Token kinds to inspect.
	 */
	public function register() {
		return array( T_OPEN_TAG );
	}

	/**
	 * Check boolean operators and expressions across several lines.
	 *
	 * @param File $phpcs_file File being checked.
	 * @param int  $stack_ptr Opening PHP token.
	 * @return int End of the file.
	 */
	public function process( File $phpcs_file, $stack_ptr ) {
		$helper = new Helpers( $phpcs_file );
		$tokens = $helper->tokens;

		foreach ( $tokens as $pointer => $token ) {

			if ( in_array( $token['code'], array( T_BOOLEAN_AND, T_BOOLEAN_OR ), true ) ) {
				$previous = $helper->previous( $pointer );

				if ( false !== $previous && $helper->last_line( $previous ) !== $token['line'] ) {
					$phpcs_file->addError( 'Keep the boolean operator at the end of the preceding condition line.', $pointer, 'OperatorAtEnd' );
				}
			}

			if ( T_EQUAL === $token['code'] ) {
				$this->check_assignment( $phpcs_file, $helper, $pointer );
			}

			if ( T_OPEN_PARENTHESIS === $token['code'] && isset( $token['parenthesis_closer'] ) && ! isset( $token['parenthesis_owner'] ) ) {
				$this->check_group( $phpcs_file, $helper, $pointer, $token['parenthesis_closer'] );
			}
		}

		return $phpcs_file->numTokens; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP_CodeSniffer API property names.
	}

	/**
	 * Find boolean operators at one expression level, excluding argument values.
	 *
	 * @param Helpers $helper Token helpers.
	 * @param int     $first First expression token.
	 * @param int     $last Last expression token.
	 * @return array Operator positions, or an empty array for a conditional value.
	 */
	private function operators( Helpers $helper, $first, $last ) {
		$tokens      = $helper->tokens;
		$operators   = array();
		$parentheses = $tokens[ $first ]['nested_parenthesis'] ?? array();

		for ( $index = $first; $index <= $last; ++$index ) {

			if (
				( $tokens[ $index ]['nested_parenthesis'] ?? array() ) !== $parentheses ||
				$tokens[ $index ]['conditions'] !== $tokens[ $first ]['conditions']
			) {
				continue;
			}

			if ( in_array( $tokens[ $index ]['code'], array( T_INLINE_THEN, T_INLINE_ELSE, T_COALESCE, T_DOUBLE_ARROW ), true ) ) {
				return array();
			}

			if ( in_array( $tokens[ $index ]['code'], array( T_BOOLEAN_AND, T_BOOLEAN_OR ), true ) ) {
				$operators[] = $index;
			}
		}

		return $operators;
	}

	/**
	 * Check an assignment whose value is a boolean expression, not a call or array.
	 *
	 * @param File    $phpcs_file File being checked.
	 * @param Helpers $helper Token helpers.
	 * @param int     $pointer Assignment operator.
	 * @return void
	 */
	private function check_assignment( File $phpcs_file, Helpers $helper, $pointer ) {
		$tokens = $helper->tokens;
		$first  = $helper->next( $pointer );
		$end    = $phpcs_file->findEndOfStatement( $pointer );
		$last   = $helper->previous( $end );

		if ( false === $first || false === $last || $first >= $last || $tokens[ $first ]['line'] === $helper->last_line( $last ) ) {
			return;
		}

		$root_first = $first;
		$root_last  = $last;

		while (
			T_OPEN_PARENTHESIS === $tokens[ $root_first ]['code'] &&
			isset( $tokens[ $root_first ]['parenthesis_closer'] ) &&
			$tokens[ $root_first ]['parenthesis_closer'] === $root_last
		) {
			$root_first = $helper->next( $root_first );
			$root_last  = $helper->previous( $root_last );
		}

		$operators = $this->operators( $helper, $root_first, $root_last );

		if ( ! $operators ) {
			return;
		}

		if ( $tokens[ $first ]['line'] === $tokens[ $pointer ]['line'] ) {
			$phpcs_file->addError( 'Start every condition of a split boolean assignment on the line after the equals sign.', $pointer, 'AssignmentFirstLine' );
		}

		$start    = $phpcs_file->findStartOfStatement( $pointer );
		$expected = $helper->first_column( $start ) + 4;

		if ( $root_first !== $first ) {
			$this->check_column( $phpcs_file, $helper, $first, $expected );

			return;
		}

		$starts = array( $first );

		foreach ( $operators as $operator ) {
			$starts[] = $helper->next( $operator );
		}

		foreach ( $starts as $condition ) {

			if ( $tokens[ $condition ]['line'] !== $tokens[ $pointer ]['line'] ) {
				$this->check_column( $phpcs_file, $helper, $condition, $expected );
			}
		}
	}

	/**
	 * Check a parenthesized boolean group split over several lines.
	 *
	 * @param File    $phpcs_file File being checked.
	 * @param Helpers $helper Token helpers.
	 * @param int     $open Opening parenthesis.
	 * @param int     $close Closing parenthesis.
	 * @return void
	 */
	private function check_group( File $phpcs_file, Helpers $helper, $open, $close ) {
		$tokens   = $helper->tokens;
		$first    = $helper->next( $open );
		$last     = $helper->previous( $close );
		$previous = $helper->previous( $open );

		if (
			false !== $previous &&
			in_array( $tokens[ $previous ]['code'], array( T_STRING, T_VARIABLE, T_CLOSE_PARENTHESIS, T_CLOSE_SQUARE_BRACKET, T_CLOSE_SHORT_ARRAY, T_ISSET, T_EMPTY, T_ARRAY, T_UNSET, T_EXIT ), true )
		) {
			return;
		}

		if ( false === $first || false === $last || $tokens[ $open ]['line'] === $tokens[ $close ]['line'] ) {
			return;
		}

		$operators = $this->operators( $helper, $first, $last );

		if ( ! $operators ) {
			return;
		}

		if ( $tokens[ $open ]['line'] === $tokens[ $first ]['line'] || $tokens[ $close ]['line'] === $helper->last_line( $last ) ) {
			$phpcs_file->addError( 'Put a split boolean group on separate lines between its opening and closing parentheses.', $open, 'GroupParentheses' );
		}

		$column = $helper->first_column( $open );

		$this->check_column( $phpcs_file, $helper, $close, $column );
		$this->check_column( $phpcs_file, $helper, $first, $column + 4 );

		foreach ( $operators as $operator ) {
			$this->check_column( $phpcs_file, $helper, $helper->next( $operator ), $column + 4 );
		}
	}

	/**
	 * Check the start column of a condition or closing parenthesis.
	 *
	 * @param File    $phpcs_file File being checked.
	 * @param Helpers $helper Token helpers.
	 * @param int     $pointer Token whose column is checked.
	 * @param int     $expected Required column.
	 * @return void
	 */
	private function check_column( File $phpcs_file, Helpers $helper, $pointer, $expected ) {

		if ( $helper->tokens[ $pointer ]['column'] !== $expected ) {
			$phpcs_file->addError( 'Align conditions at the same level; nested groups move one tab farther in.', $pointer, 'ConditionIndent' );
		}
	}
}
