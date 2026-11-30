<?php
/**
 * Shared token and blank-line handling for the formatting checks.
 *
 * @package AnyapeCodingStandard
 */

namespace AnyapeCodingStandard;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Util\Tokens;

/** Inspect spacing without treating comments or HTML as PHP statements. */
final class Helpers {
	/**
	 * File being checked.
	 *
	 * @var File
	 */
	private $file;
	/**
	 * Parsed PHP tokens.
	 *
	 * @var array
	 */
	public $tokens;
	/**
	 * Boundaries already reported during this pass.
	 *
	 * @var array
	 */
	private $reported = array();

	/**
	 * Read the file's parsed tokens.
	 *
	 * @param File $file File being checked.
	 */
	public function __construct( File $file ) {
		$this->file   = $file;
		$this->tokens = $file->getTokens();
	}

	/**
	 * Find preceding code, skipping whitespace and comments.
	 *
	 * @param int $pointer Current token.
	 * @return int|false Preceding code token.
	 */
	public function previous( $pointer ) {
		return $this->file->findPrevious( Tokens::$emptyTokens, $pointer - 1, null, true ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP_CodeSniffer API property names.
	}

	/**
	 * Find following code, skipping whitespace and comments.
	 *
	 * @param int $pointer Current token.
	 * @return int|false Following code token.
	 */
	public function next( $pointer ) {
		return $this->file->findNext( Tokens::$emptyTokens, $pointer + 1, null, true ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP_CodeSniffer API property names.
	}

	/**
	 * Find the last occupied line of a token.
	 *
	 * @param int $pointer Token to inspect.
	 * @return int Last occupied line.
	 */
	public function last_line( $pointer ) {
		return $this->tokens[ $pointer ]['line'] + substr_count( rtrim( $this->tokens[ $pointer ]['content'], "\r\n" ), "\n" );
	}

	/**
	 * Include an immediately attached comment when separating statements.
	 *
	 * @param int $pointer Statement or declaration start.
	 * @return int Start of its attached comments, or the original token.
	 */
	public function anchor( $pointer ) {
		$original = $pointer;
		$previous = $this->file->findPrevious( T_WHITESPACE, $pointer - 1, null, true );

		while (
			false !== $previous &&
			isset( Tokens::$commentTokens[ $this->tokens[ $previous ]['code'] ] ) && // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP_CodeSniffer API property names.
			$this->tokens[ $pointer ]['line'] - $this->last_line( $previous ) <= 1
		) {
			$pointer  = $previous;
			$previous = $this->file->findPrevious( T_WHITESPACE, $pointer - 1, null, true );
		}

		if ( false !== $previous && $this->last_line( $previous ) === $this->tokens[ $pointer ]['line'] ) {
			return $original;
		}

		return $pointer;
	}

	/**
	 * Require a chosen number of empty lines, keeping comments attached.
	 *
	 * Only whitespace is changed. Inline PHP tags and HTML are left alone.
	 *
	 * @param int    $pointer Statement or declaration start.
	 * @param string $code Diagnostic identifier.
	 * @param string $message Explanation displayed in the editor.
	 * @param int    $blank_lines Required empty lines; zero keeps a property group together.
	 * @return void
	 */
	public function blank_before( $pointer, $code, $message, $blank_lines = 1 ) {
		$anchor   = $this->anchor( $pointer );
		$previous = $this->file->findPrevious( T_WHITESPACE, $anchor - 1, null, true );

		if ( false === $previous || isset( $this->reported[ $anchor ] ) ) {
			return;
		}

		if ( in_array( $this->tokens[ $previous ]['code'], array( T_INLINE_HTML, T_CLOSE_TAG ), true ) ) {
			return;
		}

		$gap = $this->tokens[ $anchor ]['line'] - $this->last_line( $previous );

		if ( $gap <= 0 || $blank_lines + 1 === $gap ) {
			return;
		}

		$this->reported[ $anchor ] = true;
		$fix                       = $this->file->addFixableError( $message, $pointer, $code );

		if ( ! $fix ) {
			return;
		}

		$whitespace  = $this->file->getTokensAsString( $previous + 1, $anchor - $previous - 1, true );
		$indent      = substr( $whitespace, strrpos( "\n" . $whitespace, "\n" ) );
		$ending      = preg_match( '/\R$/', $this->tokens[ $previous ]['content'] ) ? '' : $this->file->eolChar;
		$replacement = $ending . str_repeat( $this->file->eolChar, $blank_lines ) . $indent;

		$this->file->fixer->beginChangeset();

		for ( $index = $previous + 1; $index < $anchor; ++$index ) {
			$this->file->fixer->replaceToken( $index, '' );
		}

		$this->file->fixer->addContentBefore( $anchor, $replacement );
		$this->file->fixer->endChangeset();
	}

	/**
	 * Read the column where code begins on a line.
	 *
	 * @param int $pointer Token on that line.
	 * @return int First code column, counting a tab as four columns.
	 */
	public function first_column( $pointer ) {
		$line  = $this->tokens[ $pointer ]['line'];
		$first = $pointer;

		while ( $first > 0 && $this->tokens[ $first - 1 ]['line'] === $line ) {
			--$first;
		}

		for ( $index = $first; $index <= $pointer; ++$index ) {

			if ( T_WHITESPACE !== $this->tokens[ $index ]['code'] ) {
				return $this->tokens[ $index ]['column'];
			}
		}

		return $this->tokens[ $pointer ]['column'];
	}
}
