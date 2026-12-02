<?php
/**
 * HTML of a post → Markdown.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Converts the HTML that WordPress stores (block markup included) to
 * Markdown for static site generators such as Hugo and Jekyll: headings,
 * paragraphs, emphasis, links, images with captions, lists (nested),
 * quotes, code, rules and simple tables. Anything Markdown has no syntax
 * for (an embed, a video, a form) is kept as HTML, which both generators
 * pass through.
 */
class Html_Markdown {

	/**
	 * Convert HTML to Markdown.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function convert( $html ) {
		$html = (string) $html;
		// Block comments and empty paragraphs are not content.
		$html = preg_replace( '/<!--.*?-->/s', '', $html );
		if ( '' === trim( $html ) ) {
			return '';
		}
		if ( false === strpos( $html, '<p' ) && false === strpos( $html, '<div' ) && preg_match( '/\n\s*\n/', $html ) ) {
			$html = wpautop( $html );
		}
		$doc      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$body = $doc->getElementsByTagName( 'body' )->item( 0 );
		if ( ! $body ) {
			return trim( wp_strip_all_tags( $html ) );
		}
		$out = self::blocks( $body, $doc );
		$out = preg_replace( "/\n{3,}/", "\n\n", $out );
		return trim( (string) $out ) . "\n";
	}

	/**
	 * Block-level children.
	 *
	 * @param \DOMNode     $node Parent.
	 * @param \DOMDocument $doc Document.
	 * @return string
	 */
	private static function blocks( \DOMNode $node, \DOMDocument $doc ) {
		$out    = '';
		$inline = '';
		foreach ( $node->childNodes as $child ) {
			if ( self::is_block( $child ) ) {
				if ( '' !== trim( $inline ) ) {
					$out .= trim( $inline ) . "\n\n";
				}
				$inline = '';
				$out   .= self::block( $child, $doc );
			} else {
				$inline .= self::inline( $child, $doc );
			}
		}
		if ( '' !== trim( $inline ) ) {
			$out .= trim( $inline ) . "\n\n";
		}
		return $out;
	}

	/**
	 * Whether a node is a block element.
	 *
	 * @param \DOMNode $node Node.
	 * @return bool
	 */
	private static function is_block( \DOMNode $node ) {
		return $node instanceof \DOMElement && in_array( strtolower( $node->nodeName ), [ 'p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'blockquote', 'pre', 'hr', 'table', 'figure', 'section', 'article', 'header', 'footer', 'aside', 'main', 'nav', 'iframe', 'video', 'audio', 'form', 'details', 'dl' ], true );
	}

	/**
	 * One block element.
	 *
	 * @param \DOMElement  $el Element.
	 * @param \DOMDocument $doc Document.
	 * @return string
	 */
	private static function block( \DOMElement $el, \DOMDocument $doc ) {
		$tag = strtolower( $el->nodeName );
		switch ( $tag ) {
			case 'p':
				$text = trim( self::inline_children( $el, $doc ) );
				return '' === $text ? '' : $text . "\n\n";
			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				return str_repeat( '#', (int) substr( $tag, 1 ) ) . ' ' . trim( preg_replace( '/\s+/', ' ', self::inline_children( $el, $doc ) ) ) . "\n\n";
			case 'ul':
			case 'ol':
				return self::listing( $el, $doc, 0 ) . "\n";
			case 'blockquote':
				$inner = trim( self::blocks( $el, $doc ) );
				return preg_replace( '/^/m', '> ', $inner ) . "\n\n";
			case 'pre':
				$code = $el->getElementsByTagName( 'code' )->item( 0 );
				$lang = '';
				if ( $code instanceof \DOMElement && preg_match( '/(?:^|\s)(?:language|lang)-([\w+-]+)/', $code->getAttribute( 'class' ), $m ) ) {
					$lang = $m[1];
				}
				$text = rtrim( html_entity_decode( ( $code ? $code->textContent : $el->textContent ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				$fence = false !== strpos( $text, '```' ) ? '~~~' : '```';
				return $fence . $lang . "\n" . $text . "\n" . $fence . "\n\n";
			case 'hr':
				return "---\n\n";
			case 'table':
				return self::table( $el, $doc );
			case 'figure':
				return self::figure( $el, $doc );
			case 'iframe':
			case 'video':
			case 'audio':
			case 'form':
			case 'details':
			case 'dl':
				return trim( $doc->saveHTML( $el ) ) . "\n\n";
			default:
				return self::blocks( $el, $doc );
		}
	}

	/**
	 * A figure: image (or embed) and its caption.
	 *
	 * @param \DOMElement  $el Figure.
	 * @param \DOMDocument $doc Document.
	 * @return string
	 */
	private static function figure( \DOMElement $el, \DOMDocument $doc ) {
		$caption = '';
		$body    = '';
		foreach ( $el->childNodes as $child ) {
			if ( $child instanceof \DOMElement && 'figcaption' === strtolower( $child->nodeName ) ) {
				$caption = trim( self::inline_children( $child, $doc ) );
			} elseif ( self::is_block( $child ) ) {
				$body .= self::block( $child, $doc );
			} else {
				$body .= self::inline( $child, $doc );
			}
		}
		$body = trim( $body );
		if ( '' !== $caption ) {
			$body .= "\n*" . $caption . '*';
		}
		return '' === $body ? '' : $body . "\n\n";
	}

	/**
	 * A list, with nested lists indented.
	 *
	 * @param \DOMElement  $el ul or ol.
	 * @param \DOMDocument $doc Document.
	 * @param int          $depth Nesting depth.
	 * @return string
	 */
	private static function listing( \DOMElement $el, \DOMDocument $doc, $depth ) {
		$out     = '';
		$ordered = 'ol' === strtolower( $el->nodeName );
		$number  = $el->hasAttribute( 'start' ) ? max( 1, (int) $el->getAttribute( 'start' ) ) : 1;
		$indent  = str_repeat( '    ', $depth );
		foreach ( $el->childNodes as $li ) {
			if ( ! $li instanceof \DOMElement || 'li' !== strtolower( $li->nodeName ) ) {
				continue;
			}
			$text   = '';
			$nested = '';
			foreach ( $li->childNodes as $child ) {
				if ( $child instanceof \DOMElement && in_array( strtolower( $child->nodeName ), [ 'ul', 'ol' ], true ) ) {
					$nested .= self::listing( $child, $doc, $depth + 1 );
				} elseif ( $child instanceof \DOMElement && 'p' === strtolower( $child->nodeName ) ) {
					$text .= ' ' . self::inline_children( $child, $doc );
				} else {
					$text .= self::inline( $child, $doc );
				}
			}
			$marker = $ordered ? ( $number++ ) . '.' : '-';
			$out   .= $indent . $marker . ' ' . trim( preg_replace( '/\s+/', ' ', $text ) ) . "\n" . $nested;
		}
		return $out;
	}

	/**
	 * A table as a pipe table; the first row is the header.
	 *
	 * @param \DOMElement  $el Table.
	 * @param \DOMDocument $doc Document.
	 * @return string
	 */
	private static function table( \DOMElement $el, \DOMDocument $doc ) {
		$rows = [];
		foreach ( $el->getElementsByTagName( 'tr' ) as $tr ) {
			$cells = [];
			foreach ( $tr->childNodes as $cell ) {
				if ( $cell instanceof \DOMElement && in_array( strtolower( $cell->nodeName ), [ 'td', 'th' ], true ) ) {
					$cells[] = str_replace( '|', '\|', trim( preg_replace( '/\s+/', ' ', self::inline_children( $cell, $doc ) ) ) );
				}
			}
			if ( $cells ) {
				$rows[] = $cells;
			}
		}
		if ( ! $rows ) {
			return '';
		}
		$width = max( array_map( 'count', $rows ) );
		$out   = '';
		foreach ( $rows as $i => $cells ) {
			$cells = array_pad( $cells, $width, '' );
			$out  .= '| ' . implode( ' | ', $cells ) . " |\n";
			if ( 0 === $i ) {
				$out .= '|' . str_repeat( ' --- |', $width ) . "\n";
			}
		}
		return $out . "\n";
	}

	/**
	 * Inline content of an element.
	 *
	 * @param \DOMNode     $el Element.
	 * @param \DOMDocument $doc Document.
	 * @return string
	 */
	private static function inline_children( \DOMNode $el, \DOMDocument $doc ) {
		$out = '';
		foreach ( $el->childNodes as $child ) {
			$out .= self::is_block( $child ) ? ' ' . trim( self::block( $child, $doc ) ) . ' ' : self::inline( $child, $doc );
		}
		return $out;
	}

	/**
	 * One inline node.
	 *
	 * @param \DOMNode     $node Node.
	 * @param \DOMDocument $doc Document.
	 * @return string
	 */
	private static function inline( \DOMNode $node, \DOMDocument $doc ) {
		if ( $node instanceof \DOMText ) {
			$text = preg_replace( '/\s+/', ' ', $node->textContent );
			return preg_replace( '/([\\\\`*_\[\]])/', '\\\\$1', (string) $text );
		}
		if ( ! $node instanceof \DOMElement ) {
			return '';
		}
		$tag = strtolower( $node->nodeName );
		switch ( $tag ) {
			case 'br':
				return "  \n";
			case 'strong':
			case 'b':
				$inner = trim( self::inline_children( $node, $doc ) );
				return '' === $inner ? '' : '**' . $inner . '**';
			case 'em':
			case 'i':
				$inner = trim( self::inline_children( $node, $doc ) );
				return '' === $inner ? '' : '*' . $inner . '*';
			case 'del':
			case 's':
				$inner = trim( self::inline_children( $node, $doc ) );
				return '' === $inner ? '' : '~~' . $inner . '~~';
			case 'code':
				$text = $node->textContent;
				$tick = false !== strpos( $text, '`' ) ? '``' : '`';
				return $tick . $text . $tick;
			case 'a':
				$href  = $node->getAttribute( 'href' );
				$inner = trim( self::inline_children( $node, $doc ) );
				if ( '' === $href ) {
					return $inner;
				}
				$title = $node->getAttribute( 'title' );
				return '[' . $inner . '](' . str_replace( [ ' ', ')' ], [ '%20', '%29' ], $href ) . ( '' !== $title ? ' "' . str_replace( '"', '\"', $title ) . '"' : '' ) . ')';
			case 'img':
				$src = $node->getAttribute( 'src' );
				if ( '' === $src ) {
					return '';
				}
				return '![' . str_replace( [ '[', ']' ], '', $node->getAttribute( 'alt' ) ) . '](' . str_replace( [ ' ', ')' ], [ '%20', '%29' ], $src ) . ')';
			case 'script':
			case 'style':
				return '';
			case 'span':
			case 'mark':
			case 'small':
			case 'sup':
			case 'sub':
			case 'u':
			case 'abbr':
			case 'cite':
			case 'time':
			case 'label':
			case 'font':
				return self::inline_children( $node, $doc );
			default:
				return self::inline_children( $node, $doc );
		}
	}
}
