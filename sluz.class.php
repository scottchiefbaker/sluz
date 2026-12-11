<?php

////////////////////////////////////////////////////////
// https://github.com/scottchiefbaker/sluz
// https://www.sluz.org/
////////////////////////////////////////////////////////

define('SLUZ_INLINE', '__INLINE_TEMPLATE__'); // Just a specific string

class sluz {
	// Output substituted when safe mode blocks something
	private const SAFE_MODE_PLACEHOLDER = 'safe mode enabled';

	// Built-in modifiers that may run in safe mode: functions this file
	// defines and can vouch for as pure. 'default' is not listed — it is
	// template syntax handled before the modifier loop, never a call.
	private const SAFE_MODE_MODIFIERS = ['escape', 'raw'];

	public $version       = '0.9.9';
	public $tpl_file      = null;         // The path to the TPL file
	public $inc_tpl_file  = null;         // The path to the {include} file
	public $parent_tpl    = null;         // Path to parent TPL
	public $tpl_vars      = [];           // Array of variables assigned to the TPL
	public $debug         = false;        // Enable debug mode
	public $in_unit_test  = false;        // Boolean if we are in unit testing mode

	private $var_prefix     = "sluz_pfx"; // Variable prefix for extract()
	private $var_prefix_str = null;       // Cached '$' + prefix + '_' for fast lookups
	private $php_file       = null;       // Path to the calling PHP file
	private $php_file_dir   = null;       // Path to the calling PHP directory
	private $simple_mode    = false;      // Are we in simple mode
	private $fetch_called   = false;      // Used in simple if fetch has been called
	private $inline_file    = null;       // PHP file the cached inline content belongs to
	private $inline_str     = null;       // Cached text after __halt_compiler() (null if none)
	private $char_pos       = -1;         // Character offset in the TPL
	private $escape_html    = false;      // Auto-escape HTML in variable output
	private $safe_mode      = false;      // Safe mode: never eval(); only built-in modifiers run
	private $template_root  = null;       // Optional include root (realpath'd) — enforced when set
	private $include_stack  = [];         // Active {include} chain — circular-include detection
	private $left_delim     = '{';        // Left/opening delimiter
	private $right_delim    = '}';        // Right/closing delimiter

	// Cached delimiter-dependent values — rebuilt by rebuild_delim_cache()
	private $dlre_cached       = null;
	private $drre_cached       = null;
	private $if_tag            = null;
	private $foreach_tag       = null;
	private $literal_tag       = null;
	private $close_if          = null;
	private $close_foreach     = null;
	private $else_tag          = null;
	private $elseif_tag        = null;
	private $else_start        = null;
	private $if_space_tag      = null;
	private $comment_open      = null;
	private $comment_close     = null;
	private $var_pattern       = null;
	private $foreach_pattern   = null;
	private $literal_pattern   = null;
	private $catchall_pattern  = null;
	private $if_simple_pattern = null;
	private $tokens_pattern    = null;
	private $newline_pattern   = null;
	private $empty_if_pattern  = null;

	// Syntax-only cache; values are still evaluated on every render.
	private $block_cache       = [];
	private $block_cache_limit = 128;

	public function __construct() {
		$this->var_prefix_str = '$' . $this->var_prefix . '_';
		$this->rebuild_delim_cache();
	}

	public function __destruct()  {
		// In simple mode we auto print the output
		if ($this->simple_mode && !$this->fetch_called) {
			print $this->fetch();
		}
	}

	// Assign variables to pass to the TPL
	public function assign($key, $val = null) {
		// Bulk assign (array alone); array_replace keeps integer keys and overwrites on collision
		if (is_array($key) && is_null($val)) {
			$this->tpl_vars = array_replace($this->tpl_vars, $key);
			return null;
		}

		if (!is_string($key) && !is_int($key)) {
			return $this->error_out("assign() key must be a string or int", 88201);
		}

		$this->tpl_vars[$key] = $val;
		return null;
	}

	// Convert template blocks in to output strings
	public function process_block(string $str, int $char_pos = -1) {
		$this->char_pos = $char_pos;

		$ld  = $this->left_delim;
		$rd  = $this->right_delim;
		$ret = '';

		// Simple variable replacement {$foo} or {$foo|default:"123"}
		if (str_starts_with($str, $ld . '$') && preg_match($this->var_pattern, $str, $m)) {
			$ret = $this->variable_block($m[1]);
		// If statement {if $foo}{/if}
		} elseif (str_starts_with($str, $this->if_space_tag) && str_ends_with($str, $this->close_if)) {
			$ret = $this->if_block($str);
		// Foreach {foreach $foo as $x}{/foreach}
		} elseif (str_starts_with($str, $this->foreach_tag) && preg_match($this->foreach_pattern, $str, $m)) {
			$ret = $this->foreach_block($m);
		// Include {include file='my.stpl' number='99'}
		} elseif (str_starts_with($str, $ld . 'include ')) {
			$ret = $this->include_block($str);
		// Literal {literal}Stuff here{/literal}
		} elseif (str_starts_with($str, $this->literal_tag) && preg_match($this->literal_pattern, $str, $m)) {
			$ret = $m[1];
		// Catch all for other { $num + 3 } type of blocks
		} elseif (preg_match($this->catchall_pattern, $str, $m)) {
			// Blocks must not have whitespace immediately next to the delimiters
			// e.g. {$foo } or { $foo } or { 3 + 4 } are invalid.
			$inner = $m[1];
			if ($inner !== '' && (ctype_space($inner[0]) || ctype_space($inner[-1]))) {
				list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);

				return $this->error_out("Whitespace not allowed next to delimiters <code>$str</code> in <code>$file</code> on line #$line", 50981);
			}

			$ret = $this->expression_block($str, $m);
		// If it starts with '{' (from above) but does NOT contain a closing tag
		} elseif (!str_ends_with($str, $rd)) {
			list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);
			return $this->error_out("Unclosed tag <code>$str</code> in <code>$file</code> on line #$line", 45821);
		// Something went WAY wrong
		} else {
			$ret = $str;
		}

		return $ret;
	}

	// Break the text up in to tokens/blocks to process by process_block()
	public function get_blocks($str) {
		// Parsing depends only on the template text, not the assigned values.
		$cache_key = $str;
		if (isset($this->block_cache[$cache_key])) {
			return $this->block_cache[$cache_key];
		}

		$start  = 0;
		$blocks = [];
		$slen   = strlen($str);
		$ld     = $this->left_delim;
		$rd     = $this->right_delim;
		$ldlen  = strlen($ld);
		$rdlen  = strlen($rd);

		$name_len_if      = strlen($this->if_tag);
		$name_len_foreach = strlen($this->foreach_tag);
		$name_len_literal = strlen($this->literal_tag);
		$prev_was_comment = false; // Tracks if previous construct was a comment

		// Start looking for blocks at the first delim
		$z = strpos($str, $ld);
		if ($z === false) { $z = $slen; }

		for ($i = $z; $i < $slen; $i++) {
			if ($ldlen === 1) {
				$is_open = $str[$i] === $ld;
			} else {
				$is_open = substr_compare($str, $ld, $i, $ldlen) === 0;
			}

			if ($rdlen === 1) {
				$is_closed = $str[$i] === $rd;
			} else {
				$is_closed = substr_compare($str, $rd, $i, $rdlen) === 0;
			}

			// If it's not an opening or closing tag we jump ahead to the next delim
			if (!$is_open && !$is_closed) {
				$next_open = strpos($str, $ld, $i);
				if ($next_open === false) { $next_open = $slen; }

				$next_close = strpos($str, $rd, $i);
				if ($next_close === false) { $next_close = $slen; }

				// The next char to look at is the first open/close delim
				$i = min($next_open, $next_close) -1;

				continue;
			}

			$has_len    = $start != $i;
			$is_comment = false;

			// Check to see if it's a real {} block
			if ($is_open) {
				// Bounds-safe neighbors: missing chars outside the string are
				// treated as empty (not whitespace), so a leading or trailing
				// delimiter is still parsed as a block.
				$prev_c = '';
				if ($i > 0) {
					$prev_c = $str[$i - 1];
				}

				$next_c = '';
				if ($i + $ldlen < $slen) {
					$next_c = $str[$i + $ldlen];
				}

				// If the { is surrounded by whitespace it's not a block.
				if (ctype_space($prev_c) && ctype_space($next_c)) {
					$is_open = false;
				}

				if ($next_c === "*") {
					$is_comment = true;
				}
			}

			// if it's a "{" then the block is every from the last $start to here
			if ($is_open && $has_len) {
				$len   = $i - $start;
				$block = substr($str, $start, $len);
				$start = $i;

				// Strip leading \n if previous block was a comment (comment line ending)
				if ($prev_was_comment) {
					$block = $this->ltrim_one($block, "\n");
					$prev_was_comment = false;
				}

				if ($block !== "") {
					$blocks[] = [$block, $i];
				}
			// If it's a "}" it's a closing block that starts at $start
			} elseif ($is_closed) {
				$len   = $i + $rdlen - $start;
				$block = substr($str, $start, $len);

				// If this block is an opening function tag ({if}, {foreach}, {literal}),
				// walk forward to find the matching {/if}, {/foreach}, or {/literal}.
				// Nested blocks of the same type are handled by counting open vs close tags.
				$m = null;
				if (str_starts_with($block, $this->if_tag)) {
					$c = $block[$name_len_if] ?? '';
					if ($c !== '' && $c !== '_' && !ctype_alnum($c)) { $m = 'if'; }
				} elseif (str_starts_with($block, $this->foreach_tag)) {
					$c = $block[$name_len_foreach] ?? '';
					if ($c !== '' && $c !== '_' && !ctype_alnum($c)) { $m = 'foreach'; }
				} elseif (str_starts_with($block, $this->literal_tag)) {
					$c = $block[$name_len_literal] ?? '';
					if ($c !== '' && $c !== '_' && !ctype_alnum($c)) { $m = 'literal'; }
				}

				$is_function = $m !== null;

				if ($is_function) {
					$close_tag    = $ld . "/$m" . $rd;
					$open_tag_str = $ld . $m;

					// Seed open count with occurrences inside the opening tag itself
					// (e.g. {if $x eq '{if}'} has two {if substrings)
					$open_count  = substr_count($block, $open_tag_str);
					$close_count = 0;

					// Position after the opening tag's closing } — start scanning from here
					$last_pos = $i + $rdlen;

					// Jump directly to each } instead of walking character-by-character.
					// Between consecutive } characters, count open and close tags in that
					// segment using substr_count with offset/length. Accumulating incrementally
					// avoids rescanning the entire block on every }.
					$j                   = $i + $rdlen;
					$found_close         = false;
					$first_literal_close = null; // For nested {literal} blocks

					while ($j < $slen) {
						$j = strpos($str, $rd, $j);
						if ($j === false) break;

						// Preserve the first literal close as a fallback when its payload
						// contains raw {literal} text without a matching nested close.
						if ($m === 'literal' && $first_literal_close === null) {
							$tag_end = substr($str, $j + $rdlen - strlen($close_tag), strlen($close_tag));
							if ($tag_end === $close_tag) {
								$first_literal_close = $j;
							}
						}

						$seg_len      = $j + $rdlen - $last_pos;
						$open_count  += substr_count($str, $open_tag_str, $last_pos, $seg_len);
						$close_count += substr_count($str, $close_tag, $last_pos, $seg_len);
						$last_pos     = $j + $rdlen;

						// When open and close counts match, verify this } ends the correct
						// close tag (not a coincidental } inside another construct)
						if ($open_count === $close_count) {
							$tmp = substr($str, $start, $j + $rdlen - $start);
							if (str_ends_with($tmp, $close_tag)) {
								$block       = $tmp;
								$found_close = true;
								break;
							}
						}

						$j += $rdlen;
					}

					// No matching close tag was found, so this is an unclosed
					// control block. Slurp everything to the end of the string as a
					// single unterminated block so it yields 45821 cleanly instead
					// of a wrong-code error plus leaked trailing payload.
					if (!$found_close) {
						// A literal payload may itself begin with {literal} without a
						// matching nested close. In that case its first close ends the
						// outer literal; a missing close remains an unclosed-tag error.
						if ($first_literal_close !== null) {
							$block = substr($str, $start, $first_literal_close - $start + 1);
							$found_close = true;
						} else {
							$block = substr($str, $start);
						}
					}
				}

				// The block's position in $str is fixed by the walk above; trimming
				// the literal content must not shift that, so we advance $start by
				// the original (pre-trim) length.
				$orig_block_len = strlen($block);

				// For a complete {literal} block standing alone on its lines, trim the
				// \n that belongs to the tag lines from the literal content, mirroring
				// the comment-line handling. Skipped for unclosed blocks (no {/literal}).
				if ($m === 'literal' && $found_close) {
					$ltag  = $this->literal_tag . $rd;
					$rtag  = $ld . '/literal' . $rd;
					$l_len = strlen($ltag);
					$r_len = strlen($rtag);
					$inner = substr($block, $l_len, strlen($block) - $l_len - $r_len);

					$begins_line = ($start === 0) || ($str[$start - 1] === "\n");
					$after_pos   = $start + strlen($block);
					$ends_line   = ($after_pos >= $slen) || ($str[$after_pos] === "\n");

					if ($begins_line && $inner !== "" && $inner[0] === "\n") {
						$inner = substr($inner, 1);
					}
					if ($ends_line && $inner !== "" && $inner[strlen($inner) - 1] === "\n") {
						$inner = substr($inner, 0, -1);
					}

					$block = $ltag . $inner . $rtag;
				}

				// Record the block's start, not $i (which is the closing delim or next opener),
				// so error line numbers point at the opening of the block.
				if ($block !== "") {
					$blocks[] = [$block, $start];
				}

				$prev_was_comment = false; // Non-comment block consumed, reset flag
				$start += $orig_block_len;
				$i      = $start;
			}

			// If it's a comment we slurp all the chars until the first '*}' and make that the block
			if ($is_comment) {
				$end = $this->find_ending_tag(substr($str, $start), $this->comment_open, $this->comment_close);

				// If we don't find a closing comment tag we add the half-block to the list
				// and it gets caught by "invalid block" later
				if ($end === false) {
					continue;
				}

				$end   += strlen($this->comment_close);
				$start += $end;
				$i      = $start - 1;
				$prev_was_comment = true; // So trailing \n (line ending) gets stripped
			}
		}

		// If we're not at the end of the string, add the last block
		if ($start < $slen) {
			$block = substr($str, $start);

			// Strip leading \n if trailing text follows a comment
			if ($prev_was_comment) {
				$block = $this->ltrim_one($block, "\n");
				$prev_was_comment = false;
			}

			if ($block !== "") {
				$blocks[] = [$block, $start];
			}
		}

		// If the *previous* block was an {if} or {foreach} we remove one leading \n
		// to maintain parity between input and output whitespace. ^ is the whitespace
		// we're removing.
		//
		// This allows templates like:
		//
		// {foreach $name as $x}
		// {$x}
		// {/foreach}^
		$prev_is_if  = false;
		$block_count = count($blocks);
		$if_prefix   = $ld . 'if';
		$for_prefix  = $ld . 'for';

		for ($i = 0; $i < $block_count; $i++) {
			$str       = $blocks[$i][0] ?? "";
			$cur_is_if = str_starts_with($str, $if_prefix) || str_starts_with($str, $for_prefix);

			// A combined if/foreach block (contains closing tag) should only
			// trigger trimming of the next block's \n if the payload already
			// ends with \n — otherwise the \n is content, not formatting.
			if ($cur_is_if && (str_contains($str, $this->close_if) || str_contains($str, $this->close_foreach))) {
				$cur_is_if = boolval(preg_match($this->newline_pattern, $str));

				// An {if} block with an empty payload has no newline of its own,
				// but its closing tag still sits on a line of its own, so the
				// newline that follows it is structural and gets swallowed.
				if (!$cur_is_if && str_starts_with($str, $if_prefix)) {
					$cur_is_if = boolval(preg_match($this->empty_if_pattern, $str));
				}
			}

			if ($prev_is_if) {
				$blocks[$i][0] = $this->ltrim_one($str, "\n");
			}

			$prev_is_if = $cur_is_if;
		}

		// Keep repeated renders cheap without allowing the cache to grow forever.
		if (count($this->block_cache) >= $this->block_cache_limit) {
			$this->block_cache = [];
		}
		$this->block_cache[$cache_key] = $blocks;

		return $blocks;
	}

	// This is just a wrapper function because early versions of Sluz used parse() instead of fetch()
	public function parse($tpl_file = "") {
		$ret = $this->fetch($tpl_file);

		return $ret;
	}

	// Wrapper function to make us more compatible with Smarty
	public function display($tpl_file = "") {
		print $this->fetch($tpl_file);
	}

	// Specify a path to the .stpl file, or pass nothing to let sluz 'guess'
	// Guess is 'tpls/[scriptname_minus_dot_php].stpl
	public function fetch($tpl_file = "", $parent = null) {
		if (!$this->php_file) {
			$this->php_file     = $this->get_php_file();
			$this->php_file_dir = dirname($this->php_file);
        }

		// The source to load. Differs from $tpl_file only when the simple-mode
		// default resolves to the inline section of the calling PHP file.
		// We use ABSOLUTE paths here because this may be called in the destructor which has a cwd() of '/'
		$source = $tpl_file;
		if (!$tpl_file) {
			$tpl_file = $this->guess_tpl_file($this->php_file);
			// Simple mode with no explicit file: use the inline section if the PHP file has one
			$source   = ($this->simple_mode && $this->get_inline_content() !== null) ? SLUZ_INLINE : $tpl_file;
		}

		$parent_tpl = $parent ?? $this->parent_tpl;
		if (!empty($parent_tpl)) {
			$this->assign("__CHILD_TPL", $tpl_file);
			$source = $tpl_file = $parent_tpl;
		}

		$str    = $this->get_tpl_content($source);
		$blocks = $this->get_blocks($str);
		$html   = $this->process_blocks($blocks);

		$this->fetch_called = true;

		return $html;
	}

	// Parse a string (not a file)
	public function parse_string($tpl_str) {
		$blocks = $this->get_blocks($tpl_str);
		$html   = $this->process_blocks($blocks);

		return $html;
	}

	// Guess the TPL filename based on the PHP file
	public function guess_tpl_file($php_file) {
		$base     = basename($php_file);
		$tpl_name = preg_replace('/\.php$/', '.stpl', $base);
		$ret      = "tpls/$tpl_name";

		return $ret;
	}

	// Find the calling parent PHP file (from the perspective of the sluz class)
	public function get_php_file() {
		$x    = debug_backtrace();
		$last = count($x) - 1;
		$ret  = $x[$last]['file'] ?? "";

		return $ret;
	}

	// Turn an array of blocks into output HTML
	private function process_blocks(array $blocks) {
		$html = '';

		foreach ($blocks as $x) {
			$block      = $x[0];
			$first_char = str_starts_with($block, $this->left_delim);

			// If the first char is a { it's something we need to process
			if ($first_char) {
				$char_pos  = $x[1];
				$html     .= $this->process_block($block, $char_pos);
			// It's a static text block so we just append it
			} elseif ($block !== "") {
				$html .= $block;
			}
		}

		return $html;
	}

	// True for absolute paths on Unix and Windows, plus stream wrappers.
	// Unix: '/...'. Windows (after normalizing '\' to '/'): 'C:...',
	// rooted '\foo' (-> '/foo'), and UNC '\\srv\...' (-> '//srv/...').
	// Wrappers ('phar://', 'php://', ...) are absolute — they must never
	// get a base-dir prefix. 'C:foo' (drive-relative) is treated as
	// absolute (fail closed), matching the include containment check.
	private function is_absolute_path($path) {
		if (!is_string($path) || $path === '') {
			return false;
		}

		$norm = str_replace('\\', '/', $path);
		if (str_starts_with($norm, '/')) {
			return true;
		}

		if (preg_match('/^[A-Za-z]:/', $norm)) {
			return true;
		}

		if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*://#', $path)) {
			return true;
		}

		return false;
	}

	// Load the template file into a string
	private function get_tpl_content($tpl_file) {
		// The SLUZ_INLINE marker selects the __halt_compiler() section of the PHP file
		if ($tpl_file === SLUZ_INLINE) {
			$this->tpl_file = SLUZ_INLINE;
			$inline         = $this->get_inline_content();

			if ($inline === null) {
				return $this->error_out("No inline template found in <code>$this->php_file</code>", 78135);
			}

			return $inline;
		}

		$tf = $this->tpl_file = $tpl_file;
		$str = "";

		$is_absolute = $this->is_absolute_path($tf);

		// If we know the PHP file dir, and it's not an absolute path we prepend it
		if ($this->php_file_dir && !$is_absolute) {
			$tf  = $this->php_file_dir . "/$tf";
		}

		if ($tf && !is_readable($tf)) {
			return $this->error_out("Unable to load template file <code>$tf</code>",42280);
		} elseif ($tf) {
			$str = file_get_contents($tf);
		}

		if ($str === false) { $str = ""; }

		return $str;
	}

	// Get the text after __halt_compiler() in the calling PHP file. The result is
	// cached per PHP file, so the file is read at most once per instance.
	private function get_inline_content() {
		if ($this->inline_file === $this->php_file) {
			return $this->inline_str;
		}

		$this->inline_file = $this->php_file;
		$this->inline_str  = null;

		$file = $this->php_file;
		if (!$file || !is_file($file) || !is_readable($file)) {
			return null;
		}

		$str    = file_get_contents($file);
		$offset = $this->find_inline_offset($str);

		if ($offset !== null) {
			$this->inline_str = substr($str, $offset);
		}

		return $this->inline_str;
	}

	// Byte offset just past the "__halt_compiler();" in PHP source, or null if there is
	// none. The tokenizer is used so the marker is only recognised as real code: text in
	// comments or strings is ignored, and whitespace is allowed where PHP allows it.
	// Falls back to a plain case-insensitive search if the tokenizer extension is missing.
	private function find_inline_offset($str) {
		if (!function_exists('token_get_all')) {
			$pos = stripos($str, '__halt_compiler();');
			return $pos === false ? null : $pos + 18;
		}

		$pos      = 0;
		$after_hc = false;
		foreach (token_get_all($str) as $t) {
			$text = is_array($t) ? $t[1] : $t;
			$pos += strlen($text);

			if (!$after_hc) {
				$after_hc = is_array($t) && $t[0] === T_HALT_COMPILER;
				continue;
			}

			// Only whitespace and the "()" may sit between the keyword and the ";"
			if (is_array($t) && $t[0] === T_WHITESPACE) { continue; }
			if ($t === ';') { return $pos; }
			if ($t !== '(' && $t !== ')') { $after_hc = false; }
		}

		return null;
	}

	// Find the include TPL in the {include} string
	function extract_include_file($str) {
		// {include file='foo.stpl'}
		if (preg_match("/\s(file=)(['\"].+?['\"])/", $str, $m)) {
			$xstr = $this->convert_variables_in_string($m[2]);
			$ret  = $this->peval($xstr);
		// {include 'foo.stpl'} - unofficial
		} elseif (preg_match("/\s(['\"].+?['\"])/", $str, $m)) {
			$xstr = $this->convert_variables_in_string($m[1]);
			$ret  = $this->peval($xstr);
		} else {
			list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);
			return $this->error_out("Unable to find a file in include block <code>$str</code> in <code>$file</code> on line #$line", 68493);
		}

		$this->inc_tpl_file = $ret;

		return $ret;
	}

	// Extract data from arrays and objects in the form of $foo.key.baz
	public function array_dive(string $needle, array $haystack) {
		// A flat key matching the whole name (e.g. "a.b") always wins when it
		// exists, regardless of its value. Otherwise fall through to nested lookup.
		if (array_key_exists($needle, $haystack)) {
			return $haystack[$needle];
		}

		// Fast path: no dots means the direct lookup above was the only option.
		if (!str_contains($needle, '.')) {
			return null;
		}

		// Split at the periods
		$parts = explode(".", $needle);

		// Loop through each level of the hash/object looking for elem
		$arr = $haystack;
		foreach ($parts as $elem) {
			if (is_array($arr)) {
				$arr = $arr[$elem] ?? null;
			} elseif (is_object($arr)) {
				$arr = $arr->$elem ?? null;
			} else {
				$arr = null;
			}

			// If we don't find anything stop looking
			if ($arr === null) {
				break;
			}
		}

		// If we find a scalar it's the end of the line, arrays and objects may
		// contain another branch, anything else does not count as finding something.
		if (is_scalar($arr) || is_array($arr) || is_object($arr)) {
			$ret = $arr;
		} else {
			$ret = null;
		}

		return $ret;
	}

	// Convert $cust.name.first -> $cust['name']['first'] and $num.0.3 -> $num[0][3]
	private function convert_variables_in_string($str) {
		// If there are no dollars signs it's not a variable string, nothing to do
		if (!str_contains($str, '$')) {
			return $str;
		}

		// Fast path: no dots means just prefix variables, skip callback overhead
		if (!str_contains($str, '.')) {
			$str = preg_replace('/\$(\w+)/', '$' . $this->var_prefix . '_$1', $str);

			return $str;
		}

		// Process flat arrays in the test like $cust.name or $array[3]
		$callback = array($this, 'dot_to_bracket_callback');
		$str      = preg_replace_callback('/(\$\w[\w\.]*)/', $callback, $str);

		return $str;
	}

	// Build an evalable string from a variable string
	private function dot_to_bracket_callback($m) {
		$str   = $m[1];
		$parts = explode(".", $str);

		$ret = array_shift($parts);
		$ret = "$" . $this->var_prefix . '_' . substr($ret,1);
		foreach ($parts as $x) {
			if (is_numeric($x)) {
				$ret .= "[" . $x . "]";
			} else {
				$ret .= "['" . $x . "']";
			}
		}

		return $ret;
	}

	// Spit out an error message
	public function error_out($msg, int $err_num) {
		$style = "
			.s_error {
				font-family  : sans;
				color        : #842029;
				padding      : 0.8em;
				border-radius: 4px;
				margin-bottom: 8px;
				background   : #f8d7da;
				border       : 1px solid #f5c2c7;
				max-width    : 70%;
				margin       : auto;
				min-width    : 370px;
			}

			.s_error_head {
				margin-top : 0;
				color      : white;
				text-shadow: 0px 0px 7px gray;
			}
			.s_error_num { margin-top: 1em; }
			.s_error_file {
				margin-top : 2em;
				padding-top: 0.5em;
				font-size  : .8em;
				border-top : 1px solid gray;
			}

			.s_error code {
				padding         : .2rem .4rem;
				font-size       : 1.1em;
				border-radius   : .2rem;
				background-color: #dad5d5;
				color           : #1a1a1a;
				border          : 1px solid #c2c2c2;
			}
		";

		if ($this->in_unit_test) {
			return "ERROR-$err_num";
		}

		$d    = debug_backtrace();
		$file = $d[0]['file'] ?? "";
		$line = $d[0]['line'] ?? 0;

		$title = "Sluz error #$err_num";

		$body  = "<div class=\"s_error\">\n";
		$body .= "<h1 class=\"s_error_head\">Sluz Fatal Error #$err_num</h1>";
		$body .= "<div class=\"s_error_desc\"><b>Description:</b> $msg</div>";

		if ($file && $line) {
			$body .= "<div class=\"s_error_file\">Source: <code>$file</code> #$line</div>";
		}

		$body .= "</div>\n";

		$out = "<!doctype html>
		<html lang=\"en\">
			<head>
				<meta charset=\"utf-8\">
				<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">
				<title>$title</title>
				<style>$style</style>
			</head>
			<body>
				$body
			</body>
		</html>";

		print $out;

		exit;
	}

	// A bunch of little optimizations and shortcuts
	private function micro_optimize($input) {
		// Optimize raw integers
		if (is_numeric($input)) {
			return $input;
		}

		////////////////////////////////////////////

		// Optimize simple $vars
		$first_char = $last_char = null;
		if ($input && is_string($input)) {
			$first_char = $input[0];
			$last_char  = $input[-1];
		// It's not a number or a string?
		} else {
			return $input;
		}

		// If it starts with a '$' we might be able to cheat
		if ($first_char === '$') {
			// Remove the prefix so we can look it up raw
			$new = substr($input, strlen($this->var_prefix_str));
			$ret = $this->tpl_vars[$new] ?? null;

			return $ret;
		}

		////////////////////////////////////////////

		// Optimize a simple 'string'
		if ($first_char === "'" && $last_char === "'") {
			$tmp        = substr($input,1,strlen($input) - 2);
			$is_complex = str_contains($tmp, "'");

			if (!$is_complex) {
				return $tmp;
			}
		}

		////////////////////////////////////////////

		// Optimize a simple "string"
		if ($first_char === '"' && $last_char === '"') {
			$tmp        = substr($input,1,strlen($input) - 2);
			$is_complex = str_contains($tmp, '$') || str_contains($tmp, '"');

			if (!$is_complex) {
				return $tmp;
			}
		}

		return null;
	}

	// A smart wrapper around eval()
	private function peval($str, &$err = 0) {
		$x = $this->micro_optimize($str);
		if ($x !== null) {
			return $x;
		}

		// Safe mode: nothing is ever eval()'d.
		if ($this->safe_mode) {
			return self::SAFE_MODE_PLACEHOLDER;
		}

		extract($this->tpl_vars, EXTR_PREFIX_ALL, $this->var_prefix);

		$ret = '';
		$cmd = '$ret = (' . $str. ");";

		try {
			@eval($cmd);
		} catch (Throwable $e) {
			// Ooops — parse errors AND runtime errors (undefined function,
			// undefined constant, division by zero, ...)
			$err = -1;
		}

		//k([$str, $cmd, $ret, $err], KRUMO_EXPAND_ALL);

		return $ret;
	}

	// Turn on simple mode
	public function enable_simple_mode($php_file) {
		$this->php_file     = $php_file;
		$this->php_file_dir = dirname($php_file);
		$this->simple_mode  = true;
	}

	///////////////////////////////////////////////////////////////////////////////
	///////////////////////////////////////////////////////////////////////////////

	// parse a simple variable
	private function variable_block($str) {
		// If it has a '|' it's either a function call or 'default'
		// $mod_names collects the lowercased names of modifiers that actually
		// ran — the auto-escape opt-out compares these, never raw chain text.
		$mod_names = [];
		$ppos      = strpos($str, '|');

		if ($ppos !== false) {
			$key = substr($str, 0, $ppos);
			$mod = substr($str, $ppos + 1);

			$tmp        = $this->array_dive($key, $this->tpl_vars) ?? "";
			$is_nothing = ($tmp === "");
			$is_default = str_contains($mod, "default:");

			// If there's a default, extract just the default value and
			// rebuild $mod to contain only chained modifiers after it
			if ($is_default) {
				$p           = explode("default:", $mod, 2);
				$dval        = $p[1] ?? "";
				$pattern     = '/\|(?![^"]*"(?:(?:[^"]*"){2})*[^"]*$)/';
				$dparts      = preg_split($pattern, $dval, 2);
				$raw_default = trim($dparts[0] ?? "");

				// The default must be a quoted string literal or a numeric literal.
				// Anything else (bare words, empty, variables, expressions) is invalid.
				$is_quoted_str = preg_match('/^(["\']).*\1$/s', $raw_default) === 1;
				$is_numeric    = is_numeric($raw_default);

				if (!$is_quoted_str && !$is_numeric) {
					list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);
					$msg = "Unquoted default value <code>$raw_default</code> in <code>$file</code> on line #$line";
					return $this->error_out($msg, 31558);
				}

				$err         = 0;
				$default_val = $this->peval($this->convert_variables_in_string($raw_default), $err);
				if ($err) {
					list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);
					$msg = "Invalid default value <code>$raw_default</code> in <code>$file</code> on line #$line";
					return $this->error_out($msg, 31558);
				}

				if ($is_nothing) {
					$pre = $default_val;
				} else {
					$pre = $tmp;
				}

				$mod = $dparts[1] ?? "";
			} else {
				$pre = $tmp;
			}

			// Each modifier is separated by a `|` so we split on those chars
			// but we have to be careful NOT to split on quoted `|` because they
			// might be params
			if ($mod) {
				$pattern = '/\|(?![^"]*"(?:(?:[^"]*"){2})*[^"]*$)/';
				$parts   = preg_split($pattern, $mod);

				// Safe mode: only built-in modifiers (escape, raw — the
				// functions defined in this file) may ever be called. Check
				// the whole chain up front: one non-built-in link blocks
				// everything, so no template-supplied name can ever reach
				// a function call. Names are matched case-insensitively,
				// like is_callable() itself.
				if ($this->safe_mode) {
					foreach ($parts as $safe_part) {
						$safe_x    = preg_split('/:/', $safe_part);
						$safe_name = strtolower($safe_x[0] ?? "");
						if (!preg_match('/^\w+$/', $safe_name) || !in_array($safe_name, self::SAFE_MODE_MODIFIERS, true)) {
							return self::SAFE_MODE_PLACEHOLDER;
						}
					}
				}

				// Loop through each modifier (chaining)
				foreach ($parts as $mod) {
					$x         = preg_split("/:/", $mod);
					$func      = $x[0] ?? "";
					$param_str = $x[1] ?? "";
					$params    = [$pre];

					$mod_names[] = strtolower($func);

					if ($param_str !== "") {
						// Split on commas, but only those NOT inside double quotes.
						$new = preg_split('/,(?=(?:[^"]*"[^"]*")*[^"]*$)/', $param_str);

						foreach ($new as $raw_param) {
							$err   = 0;
							$value = $this->peval($raw_param, $err);

							// Non-numeric, unquoted params are not valid PHP expressions
							if ($err) {
								list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);
								$msg = "Unquoted function parameter <code>$raw_param</code> in <code>$file</code> on line #$line";
								return $this->error_out($msg, 31558);
							}

							$params[] = $value;
						}
					}

					//k([$str, $parts, $func, $new, $params]);
					//printf("Calling: %s([%s])<br />\n", $func, join(", ", $params[0]));

					if (!is_callable($func)) {
						list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);
						return $this->error_out("Unknown function call <code>$func</code> in <code>$file</code> on line #$line", 47204);
					}

					try {
						$pre = call_user_func_array($func, $params);
					} catch (Exception $e) {
						$msg = "Exception: " . $e->getMessage();
						return $this->error_out($msg, 79134);
					} catch (TypeError $e) {
						$msg = "TypeError: " . $e->getMessage();
						return $this->error_out($msg, 58200);
					} catch (\Error $e) {
						// Other engine errors (e.g. ValueError) are reported as exceptions
						$msg = "Exception: " . $e->getMessage();
						return $this->error_out($msg, 79134);
					}
				}
			}

			$ret = $pre;
		} else {
			$ret = $this->array_dive($str, $this->tpl_vars) ?? "";
		}

		// Objects cannot be rendered as scalar template output. Require explicit
		// property access (e.g. {$user.name}) or iteration instead.
		if (is_object($ret)) {
			list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);
			$msg = "Cannot output an object directly; access a property or iterate it in <code>$file</code> on line #$line";
			return $this->error_out($msg, 18933);
		}

		// Array used as a scalar should silently convert to a string
		if (is_array($ret)) {
			return 'Array';
		}

		// Auto-escape HTML unless a modifier that ran already escaped the
		// value (escape) or explicitly opted out (raw). Compare parsed names
		// of executed modifiers — never raw chain text — so parameters
		// containing "raw"/"escape" can't bypass escaping, and a modifier
		// chained after escape can't trigger double-escaping.
		if ($this->escape_html) {
			$opted_out = in_array('escape', $mod_names, true) || in_array('raw', $mod_names, true);
			if (!$opted_out) {
				$ret = htmlspecialchars((string) $ret, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			}
		}

		return $ret;
	}

	// Find the line/column based on char offset in a file
	private function get_char_location($pos, $tpl_file) {
		// If we're in an {include} the tpl is that temporarily
		if ($this->inc_tpl_file) {
			$tpl_file = $this->inc_tpl_file;
		}
		$str = $this->get_tpl_content($tpl_file);

		// Error catching...
		if ($pos < 0) {
			return [-1, -1, $tpl_file];
		}

		$line = 1;
		$col  = 0;
		for ($i = 0; $i < strlen($str); $i++) {
			$col++;
			$char = $str[$i];

			if ($char === "\n") {
				$line++;
				$col = 0;
			}

			if ($pos === $i) {
				$ret = [$line, $col, $tpl_file];
				return $ret;
			}
		}

		if ($pos === strlen($str)) {
			return [$line, $col, $tpl_file];
		}

		return [-1, -1, $tpl_file];
	}

	// Fast-path evaluator for simple variable conditions and binary comparisons
	// in {if}/{elseif} conditions, e.g. "$user.active", "$var > 10",
	// "$user.role == 'admin'", "$x != $y".
	// This avoids the extract()+eval() overhead (which recompiles PHP
	// source on every call) for the overwhelming majority of real-world
	// template conditions. Returns null if the condition doesn't match
	// this strict shape, signalling the caller to fall back to peval().
	private function try_fast_condition($cond) {
		$cond = trim($cond);

		// Standalone variables, including dotted paths
		static $var_re = '/^(!)?\$(\w[\w.]*)$/';
		if (preg_match($var_re, $cond, $vm)) {
			$value = $this->array_dive($vm[2], $this->tpl_vars);

			if ($vm[1]) {
				return !$value;
			} else {
				return (bool) $value;
			}
		}

		// One variable, one comparison operator, and one scalar operand.
		static $re = '/^\$(\w[\w.]*)\s*(===|!==|==|!=|>=|<=|>|<)\s*(.+)$/s';
		if (!preg_match($re, $cond, $m)) {
			return null;
		}

		$left = $this->array_dive($m[1], $this->tpl_vars);
		$op   = $m[2];
		$rhs  = trim($m[3]);

		// Resolve the right-hand side: quoted string literal, numeric
		// literal, or another $var(.path)*. Anything more complex
		// (function calls, arithmetic, boolean operators, parens) is
		// rejected so it falls back to the safe eval() path.
		if ($rhs === '') {
			return null;
		}

		$first = $rhs[0];
		$last  = $rhs[-1];

		if (($first === "'" || $first === '"') && $first === $last && strlen($rhs) >= 2) {
			$inner = substr($rhs, 1, -1);
			// Reject if the inner content still has the quote char (could
			// be an escaped/complex string) or a backslash (escape seq).
			if (str_contains($inner, $first) || str_contains($inner, '\\')) {
				return null;
			}
			$right = $inner;
		} elseif (is_numeric($rhs)) {
			$right = $rhs + 0;
		} elseif ($first === '$' && preg_match('/^\$(\w[\w.]*)$/', $rhs, $rm)) {
			$right = $this->array_dive($rm[1], $this->tpl_vars);
		} else {
			return null;
		}

		switch ($op) {
			case '==':  return $left == $right;
			case '!=':  return $left != $right;
			case '===': return $left === $right;
			case '!==': return $left !== $right;
			case '>':   return $left > $right;
			case '>=':  return $left >= $right;
			case '<':   return $left < $right;
			case '<=':  return $left <= $right;
		}

		return null;
	}

	// Parse an if statement
	private function if_block($str) {
		$ld = $this->left_delim;

		// If it's a simple {if $name}Output{/if} we can save a lot of
		// time parsing detailed rules
		// i.e. there is no {else} or {elseif}
		$is_simple = (strpos($str, $this->else_start, strlen($ld) + 6) === false);

		if ($is_simple) {
			preg_match($this->if_simple_pattern, $str, $m);
			$cond    = $m[1] ?? "";
			$payload = $m[2] ?? "";

			// This makes input -> output whitespace more correct
			$payload  = $this->ltrim_one($payload, "\n");

			// Try the fast path (simple comparisons)
			$fast = $this->try_fast_condition($cond);
			if ($fast !== null) {
				$pass = $fast;
			} elseif ($this->safe_mode) {
				// Safe mode: conditions the fast path can't handle fail closed
				$pass = false;
			} else {
				$err  = 0;
				$pass = $this->peval($this->convert_variables_in_string($cond), $err);
				if ($err) {
					list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);
					return $this->error_out("Unable to evaluate condition <code>$cond</code> in <code>$file</code> on line #$line", 18933);
				}
			}

			if (!$pass) {
				return "";
			}

			$blocks = $this->get_blocks($payload);

			return $this->process_blocks($blocks);
		}

		// Complex path: walk the tokens once, evaluating each condition as soon
		// as its payload is accumulated, and short-circuit on the first match.
		$toks     = $this->get_tokens($str);
		$num      = count($toks);
		$nested   = 0;
		$cur      = '';
		$cur_cond = null;
		$first    = true;

		// Process each token in order, tracking {if} nesting depth and accumulating
		// the current branch's payload until a control boundary (or {/if}) is hit
		for ($i = 0; $i < $num; $i++) {
			$item = $toks[$i];

			if (str_starts_with($item, $this->if_tag)) { $nested++; }
			if ($item === $this->close_if)             { $nested--; }

			// Determine if this token is an if-control boundary ({if}, {elseif}, {else})
			// at nesting level 1. Nested {if}/{/if} pairs are treated as payload content.
			$is_ctrl   = false;
			$next_cond = null;
			if ($nested === 1) {
				if ($item === $this->else_tag) {
					$is_ctrl   = true;
					$next_cond = true;
				} elseif (str_starts_with($item, $this->if_space_tag)) {
					$is_ctrl   = true;
					$next_cond = trim(substr($item, strlen($ld) + 3, -strlen($this->right_delim)));
				} elseif (str_starts_with($item, $this->elseif_tag)) {
					$is_ctrl   = true;
					$next_cond = trim(substr($item, strlen($ld) + 7, -strlen($this->right_delim)));
				}
			}

			// The last token always acts as a control boundary so its
			// preceding payload is captured
			if ($i === $num - 1) {
				$is_ctrl = true;
			}

			// At a control boundary, test the just-completed payload's condition;
			// on the first match, process and return immediately
			if ($is_ctrl) {
				if (!$first) {
					if ($cur_cond === true) {
						$passed = true;
					} else {
						$fast = $this->try_fast_condition((string) $cur_cond);
						if ($fast !== null) {
							$passed = $fast;
						} elseif ($this->safe_mode) {
							// Safe mode: fail closed — skip this branch.
							$passed = false;
						} else {
							$err    = 0;
							$passed = (bool) $this->peval($this->convert_variables_in_string((string) $cur_cond), $err);
							if ($err) {
								list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);
								return $this->error_out("Unable to evaluate condition <code>$cur_cond</code> in <code>$file</code> on line #$line", 18933);
							}
						}
					}

					if ($passed) {
						$cur    = $this->ltrim_one($cur, "\n");
						$blocks = $this->get_blocks($cur);

						return $this->process_blocks($blocks);
					}
				}

				$first    = false;
				$cur      = '';
				$cur_cond = $next_cond;
			} else {
				$cur .= $item;
			}
		}

		return "";
	}

	// The effective include root for containment checks: an explicit
	// setTemplateRoot() always wins; otherwise safe mode falls back to the
	// base that include paths already resolve against (the calling PHP
	// script's dir in simple mode, CWD otherwise). Null means no containment.
	private function include_root_realpath() {
		if ($this->template_root !== null) {
			return $this->template_root;
		}

		if (!$this->safe_mode) {
			return null;
		}

		$base = $this->php_file_dir ?: getcwd();

		if ($base === false) {
			return null;
		}

		return realpath($base);
	}

	// Validate a template-supplied include name. $raw_name is the filename
	// as written in the template (before any base-dir prefix); $real is the
	// pre-computed realpath() of the fully resolved path (false when the
	// file doesn't exist yet). Returns true when allowed, or an error code.
	private function include_path_check(string $raw_name, $real) {
		// Null bytes make PHP filesystem functions throw a ValueError;
		// reject them in every mode (the no-PHP-diagnostics rule).
		if (str_contains($raw_name, "\0")) {
			return 52893;
		}

		// Containment applies in safe mode, or whenever an explicit
		// template root has been set via setTemplateRoot().
		$root = $this->include_root_realpath();
		if ($root === null) {
			return true;
		}

		// Cheap syntactic early-outs on the template-supplied name. They
		// also cover nonexistent paths, so {include file='/etc/bogus'}
		// reports "not allowed" rather than "unable to load".
		$norm = str_replace('\\', '/', $raw_name);
		// Absolute means Unix '/', Windows drive/UNC, or a stream wrapper.
		if ($this->is_absolute_path($raw_name)) {
			return 52893;
		}

		// Any '..' segment is traversal, even one that stays inside the root.
		if (in_array('..', explode('/', $norm), true)) {
			return 52893;
		}

		// realpath containment — the backstop that catches symlink escapes:
		// a link stored inside the root but pointing outside is rejected here.
		if ($real !== false && $real !== $root && !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
			return 52893;
		}

		return true;
	}

	// Parse an include block
	private function include_block($str) {
		// Include blocks may modify tpl vars, so we save them here
		$save    = $this->tpl_vars;
		$inc_tpl = $this->extract_include_file($str);

		// In unit-test mode error_out() returns "ERROR-<code>" instead of
		// printing and exiting, so a missing/blank include file comes back
		// as an error string rather than a filename. Propagate it rather
		// than treating the error text as a template to load.
		if (str_starts_with($inc_tpl, 'ERROR-')) {
			return $inc_tpl;
		}

		// The filename as written in the template, before any base-dir
		// prefix. Syntactic rules apply to the ask; containment to the
		// resolution (the prefix would otherwise make every simple-mode
		// include look "absolute").
		$raw_name = $inc_tpl;

		// An explicit setTemplateRoot() is a Smarty-style base directory:
		// relative names resolve against it (and must stay inside it).
		// Without one, resolution is unchanged — the calling script's dir
		// in simple mode, CWD otherwise.
		$is_abs = $this->is_absolute_path($raw_name);

		if ($this->template_root !== null && !$is_abs) {
			$inc_tpl = $this->template_root . "/$inc_tpl";
		} elseif ($this->php_file_dir) {
			$inc_tpl = $this->php_file_dir . "/$inc_tpl";
		}

		// Null bytes crash realpath() and the filesystem functions with a
		// ValueError, so they must never be passed through. When present,
		// skip the realpath entirely; include_path_check() rejects the
		// name with 52893 right after.
		$real = false;
		if (!str_contains($inc_tpl, "\0")) {
			$real = realpath($inc_tpl);
		}

		// A template that includes itself (directly or via a cycle) would
		// recurse forever. Reject exact repeats on the active chain — in
		// BOTH modes, because this is a crash rather than a policy choice.
		if ($real !== false && in_array($real, $this->include_stack, true)) {
			$this->inc_tpl_file = null;
			list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);
			return $this->error_out("Circular include <code>$inc_tpl</code> in <code>$file</code> on line #$line", 52894);
		}

		// In safe mode (or with an explicit template root set via
		// setTemplateRoot()) the include must resolve inside the root.
		$check = $this->include_path_check($raw_name, $real);
		if ($check !== true) {
			$this->inc_tpl_file = null;
			list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);
			return $this->error_out("Include path not allowed <code>$inc_tpl</code> in <code>$file</code> on line #$line", $check);
		}

		// Extra variables to include sub templates
		if (preg_match_all("/(\w+)=(['\"](.+?)['\"])/", $str, $m)) {
			for ($i = 0; $i < count($m[0]); $i++) {
				$key = $m[1][$i] ?? "";
				$val = $m[2][$i] ?? "";

				// We skip the file='header.stpl' option
				if ($key === 'file') { continue; }

				$val = $this->convert_variables_in_string($val);
				$val = $this->peval($val);

				$this->assign($key, $val);
			}
		}

		if (!is_file($inc_tpl) || !is_readable($inc_tpl)) {
			$this->inc_tpl_file = null; // Clear temp override so this error displays correctly
			list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);
			return $this->error_out("Unable to load include template <code>$inc_tpl</code> in <code>$file</code> on line #$line", 18485);
		}

		$str    = file_get_contents($inc_tpl);
		$blocks = $this->get_blocks($str);

		// Track the active include chain so the cycle check above can
		// reject repeats further down the chain.
		$this->include_stack[] = $real;
		$ret    = $this->process_blocks($blocks);
		array_pop($this->include_stack);

		// Restore the TPL vars to pre 'include' state
		$this->tpl_vars     = $save;
		$this->inc_tpl_file = null; // Clear temp override

		return $ret;
	}

	// Remove ONE \n from the beginning of a string
	function ltrim_one(string $str, $char) {
		if (isset($str[0]) && $str[0] === $char) {
			return substr($str, 1);
		}

		return $str;
	}

	// Convert an object to an array of its PUBLIC properties only.
	// A raw (array) cast exposes private ("\0Class\0prop") and protected
	// ("\0*\0prop") values with NUL-mangled keys, which a template could
	// then iterate and print. Both visibility markers contain a NUL byte,
	// which cannot appear in a normal property name, so any key holding
	// one is dropped. This is visibility-correct for every class, so it
	// also holds when a sluz instance itself is iterated.
	private function object_to_array_public($obj) {
		if ($obj instanceof Traversable) {
			return iterator_to_array($obj);
		}

		$ret = [];

		foreach ((array) $obj as $k => $v) {
			if (!str_contains((string) $k, "\0")) {
				$ret[$k] = $v;
			}
		}

		return $ret;
	}

	// Parse a foreach block
	private function foreach_block($m) {
		// Resolve simple and dotted sources directly instead of using peval().
		$src     = $this->array_dive(substr($m[1], 1), $this->tpl_vars); // src array
		$okey    = $m[2]; // orig key
		$oval    = $m[4]; // orig val
		$payload = $m[5]; // code block to parse on iteration
		$payload = $this->ltrim_one($payload, "\n"); // Input -> Output \n parity
		$blocks  = $this->get_blocks($payload);

		// If $src isn't an array we convert it to one so foreach doesn't barf.
		// Objects are not wrapped: they iterate over their public properties.
		if (isset($src) && !is_array($src) && !is_object($src)) {
			$src = [$src];
		// This prevents an E_WARNING on null (but doesn't output anything)
		} elseif (is_null($src)) {
			$src = [];
		}

		// Convert objects to an array of public properties so count() and
		// the foreach below work uniformly without exposing internals
		if (is_object($src)) {
			$src = $this->object_to_array_public($src);
		}

		// Save the current values so we can restore them later
		$save = $this->tpl_vars;

		// Check to see if the block contains any of the FOREACH special vars
		$need_meta = str_contains($payload, '$__FOREACH');

		$ret  = '';
		$idx  = 0;
		$last = count($src) - 1;
		foreach ($src as $key => $val) {
			if ($need_meta) {
				$this->tpl_vars['__FOREACH_FIRST'] = ($idx === 0);
				$this->tpl_vars['__FOREACH_LAST']  = ($idx === $last);
				$this->tpl_vars['__FOREACH_INDEX'] = $idx;
			}

			// This is a key/val pair: foreach $key => $val
			if ($oval) {
				$this->tpl_vars[$okey] = $key;
				$this->tpl_vars[$oval] = $val;
			// This is: foreach $array as $item
			} else {
				$this->tpl_vars[$okey] = $val;
			}

			$ret .= $this->process_blocks($blocks);

			$idx++;
		}

		// Restore the TPL vars to the version before the {foreach} started
		$this->tpl_vars = $save;

		return $ret;
	}

	// Parse a simple expression block — the catch-all for {…} blocks that
	// aren't variables, if/foreach/include/literal. Covers math ({3 + 4}),
	// string ops ({"hello" . " world"}), and bare variable expressions.
	//
	// $str is the full block e.g. "{$x + 3}", $m[1] is the inner content "$x + 3".
	private function expression_block($str, $m) {
		$blk = $m[1] ?? "";

		// Cheap pre-filter: skip eval entirely if the block contains none of
		// the characters that could form a valid PHP expression (no quotes,
		// digits, $, or parens). These are bare words like {foo} or stray
		// braces — nothing evaluable.
		if (!preg_match("/[\"\d$(]/", $blk)) {
			list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);
			return $this->error_out("Unknown block type <code>$str</code> in <code>$file</code> on line #$line", 73467);
		}

		// Convert variables in the block to their real values
		$after = $this->convert_variables_in_string($blk);
		$ret   = $this->peval($after, $err);

		// peval sets $err to -1 on a ParseError; also reject non-scalar
		// results (null, false, objects, arrays) — only strings and
		// numbers are valid template output.
		if ($err || !(is_string($ret) || is_numeric($ret))) {
			list($line, $col, $file) = $this->get_char_location($this->char_pos, $this->tpl_file);
			return $this->error_out("Unknown tag <code>$str</code> in <code>$file</code> on line #$line", 18933);
		}

		return $ret;
	}

	// Find the position of the closing tag in a string. This *IS* nesting aware
	function find_ending_tag($haystack, $open_tag, $close_tag) {
		// Do a quick check up to the FIRST closing tag to see if we find it
		$pos        = strpos($haystack, $close_tag);
		$substr     = substr($haystack,0, $pos);
		$open_count = substr_count($substr, $open_tag);

		if ($open_count === 1) {
			return $pos;
		}

		// This is the FULL search, where we keep adding chunks of the string looking for
		// the close tag, and then checking if the open tags match the close tags

		// We skip ahead past the first match above because we know there isn't a match in
		// the first X characters
		$close_len = strlen($close_tag);
		$offset    = $pos + $close_len;

		// We only go five deep... this prevents endless loops
		// No one should need more than five levels of nested comments
		for ($h = 0; $h < 5; $h++) {
			$pos = strpos($haystack, $close_tag, $offset);

			if ($pos === false) {
				return false;
			}

			$substr = substr($haystack, 0, $pos + $close_len);

			// If we find the end delimiter and the open/closed tag count is the same
			$open_count  = substr_count($substr, $open_tag);
			$close_count = substr_count($substr, $close_tag);

			if ($open_count === $close_count) {
				return $pos;
			}

			$offset = $pos + $close_len;
		}

		return false;
	}

	// Break up a string into tokens: pieces of {} and the text between them
	function get_tokens($str) {
		return preg_split($this->tokens_pattern, $str, 0, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
	}

	// Get/Set parent tpl
	function parent_tpl($tpl) {
		if (isset($tpl)) {
			$this->parent_tpl = $tpl;

			return $this->parent_tpl;
		} else {
			return $this->parent_tpl;
		}
	}

	// Rebuild all cached delimiter-dependent values
	private function rebuild_delim_cache() {
		$ld = $this->left_delim;
		$rd = $this->right_delim;

		$this->dlre_cached = preg_quote($ld, '/');
		$this->drre_cached = preg_quote($rd, '/');

		$ldre = $this->dlre_cached;
		$rdre = $this->drre_cached;

		// Matches one or more chars that do not begin the right delimiter
		if (strlen($rd) === 1) {
			$rd_run = '[^' . $rdre . ']';
		} else {
			$rd_run = '(?:(?!' . $rdre . ')[\s\S])';
		}

		$this->if_tag        = $ld . 'if';
		$this->foreach_tag   = $ld . 'foreach';
		$this->literal_tag   = $ld . 'literal';
		$this->close_if      = $ld . '/if' . $rd;
		$this->close_foreach = $ld . '/foreach' . $rd;
		$this->else_tag      = $ld . 'else' . $rd;
		$this->elseif_tag    = $ld . 'elseif ';
		$this->else_start    = $ld . 'else'; // Matches '{else' and '{elseif'
		$this->if_space_tag  = $ld . 'if ';
		$this->comment_open  = $ld . '*';
		$this->comment_close = '*' . $rd;

		$this->var_pattern       = '/^'  . $ldre . '\$(\w[\w.]*(?:\|.*)?)' . $rdre . '$/';
		$this->foreach_pattern   = '/^'  . $ldre . 'foreach\s+(\$\w[\w.]*)\s+as\s+\$(\w+)(\s*=>\s*\$(\w+))?\s*' . $rdre . '(.+)' . $ldre . '\/foreach' . $rdre . '$/s';
		$this->literal_pattern   = '/^'  . $ldre . 'literal' . $rdre . '(.+)' . $ldre . '\/literal' . $rdre . '$/s';
		$this->catchall_pattern  = '/^'  . $ldre . '(.+)' . $rdre . '$/s';
		$this->if_simple_pattern = '/'   . $ldre . 'if (.+?)' . $rdre . '(.+)' . $ldre . '\/if' . $rdre . '/s';
		$this->tokens_pattern    = '/('  . $ldre . $rd_run . '+' . $rdre . ')/';
		$this->newline_pattern   = '/\n' . $ldre . '\/\w+' . $rdre . '$/s';

		// An {if} block with no content at all, e.g. {if $x}{/if} or
		// {if $x}{else}{/if}. The tags are adjacent so there is no payload.
		$this->empty_if_pattern  = '/^' . $ldre . 'if ' . $rd_run . '*' . $rdre . '(' . $ldre . 'else' . $rdre . '|' . $ldre . 'elseif ' . $rd_run . '*' . $rdre . ')*' . $ldre . '\/if' . $rdre . '$/s';
	}

	// Enable/disable auto-escaping of HTML in variable output
	public function setEscapeHtml($enable = true) {
		$this->escape_html = (bool) $enable;

		return $this;
	}

	// Enable/disable safe mode. When on, nothing is ever eval()'d and only
	// built-in modifiers may run: 'default' substitutes a literal value
	// (evaluated without eval()), and 'escape'/'raw' — the functions defined
	// in this file — are the only modifier calls ever made. Any other
	// modifier, and anything that would have been eval()'d, becomes the
	// placeholder string 'safe mode enabled'. Complex {if}/{elseif} conditions
	// that the fast path can't handle fail closed (the branch is skipped).
	// {include} paths must resolve inside the include root (see setTemplateRoot()).
	public function setSafeMode($enable = true) {
		$this->safe_mode = (bool) $enable;

		return $this;
	}

	// Set the directory that {include} paths must resolve inside. When set
	// this is enforced in BOTH modes — calling it is opt-in, so templates
	// behave exactly as before until you do. Safe mode enforces containment
	// even without this, using the calling script's dir (simple mode) or
	// CWD as the root. The root is realpath()'d once, up front, so symlink
	// tricks can't move the goalposts later.
	public function setTemplateRoot($dir) {
		$real = false;
		if (is_string($dir) && $dir !== '') {
			$real = realpath($dir);
		}

		if ($real === false || !is_dir($real)) {
			throw new \InvalidArgumentException("Template root must be a readable directory");
		}

		$this->template_root = $real;

		return $this;
	}

	// True for a non-empty string whose every character is neither ordinary
	// text (alphanumeric, '_', whitespace/control) nor sluz syntax (*, $,
	// quotes, backslash, /, |, :, parens) — the get_blocks() scanner would
	// otherwise match them in prose or inside valid constructs.
	private function is_valid_delimiter($d) {
		// is_string first: strlen(null) is deprecated and strlen([]) is a
		// TypeError, neither of which we want escaping from here.
		if (!is_string($d) || $d === '') {
			return false;
		}

		for ($i = 0, $len = strlen($d); $i < $len; $i++) {
			$c = $d[$i];
			if (ctype_alnum($c) || $c === '_' || ctype_space($c) || ctype_cntrl($c) || str_contains('*$/\'"\\|:()', $c)) {
				return false;
			}
		}

		return true;
	}

	// Set alternate delimiters (default is { / }). Delimiters may be multi-character
	// (e.g. '<<' and '>>') but must be non-empty and different from each other.
	// Comment delimiters are derived: left_delim + '*' and '*' + right_delim
	//
	// Validation runs before any state changes, so a rejected call leaves
	// the current delimiters (and their parsed-block cache) untouched.
	public function set_delimiters($left, $right) {
		if (!$this->is_valid_delimiter($left) || !$this->is_valid_delimiter($right)) {
			throw new \InvalidArgumentException(
				"Delimiters must be non-empty and contain no alphanumeric, whitespace, or reserved sluz syntax characters (*, \$, quotes, backslash, /, |, :, parentheses)"
			);
		}

		if ($left === $right) {
			throw new \InvalidArgumentException("Left and right delimiters must be different");
		}

		$this->left_delim  = $left;
		$this->right_delim = $right;
		$this->block_cache = []; // Parsed block boundaries depend on the delimiters.

		$this->rebuild_delim_cache();

		return $this;
	}
}

// Safely encode a value to prevent XSS. Supports 'html' (default), 'url', and 'js'.
function escape($str, $type = 'html') {
	// Arrays can't be cast to string without a PHP diagnostic; follow the
	// same array-as-scalar policy as variable_block() ('Array').
	if (is_array($str)) {
		$str = 'Array';
	} else {
		$str = (string) $str;
	}

	if ($type === 'html') {
		return htmlspecialchars($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	} elseif ($type === 'url') {
		return rawurlencode($str);
	} elseif ($type === 'js') {
		return json_encode($str, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
	} else {
		return "Unknown escape type '$type' #65491";
	}
}

// Return value unchanged — used with setEscapeHtml() to opt out of auto-escaping
function raw($str) {
	return $str;
}

// This function is *OUTSIDE* of the class so it can be called separately without
// instantiating the class
function sluz($one, $two = null) {
	static $s;

	if (!$s) {
		$s = new sluz();
		$d    = debug_backtrace();
		$last = array_shift($d);
		$file = $last['file'];

		$s->enable_simple_mode($file);
	}

	$s->assign($one, $two);

	return $s;
}

// vim: tabstop=4 shiftwidth=4 noexpandtab autoindent softtabstop=4
