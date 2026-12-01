<?php


require_once ("TeXCompilationMode.php");


/** TeXGenerator bundles all functions for transforming Wiki contents into Latex source */

class TeXGenerator {


/** generate stuff to be placed into the preamble (before begin{document}) 
 *  this is of particular importance for those parts of the preamble which cannot be precompiled or which we want to add dynamically
 */

/** dynamic preamble
 *  Contains stuff for the preamble which comes after the precompilaiton directive since it cannot be precompiled but needs to be in before \begin{document}
 *  and which might depend dynamically on the tag or attributes
 */

private static function dynamicPreamble ($ar, $tag) {
  global $wgServer, $wgScriptPath;
  $stuff = "";

  $stuff = $stuff."\\def\\dantePrefix{"."/var/www/html/".$wgScriptPath."}";    // TODO: what is this ????

  // SANS:  array key   "sans"  turns the default font into a sans serif font
  if ( array_key_exists ( "sans", $ar ) ) { $stuff = $stuff."\\renewcommand{\\familydefault}{\\sfdefault}"; }

  // LOCALIZATION: array keys  de, nde, babel, en   and  default: english
  if      ( array_key_exists ( "de",    $ar ) )  { $stuff = $stuff."\\usepackage[shorthands=off,german]{babel}";            }
  else if ( array_key_exists ( "nde",   $ar ) )  { $stuff = $stuff."\\usepackage[shorthands=off,ngerman]{babel}";           }
  else if ( array_key_exists ( "babel", $ar ) )  { $stuff = $stuff."\\usepackage[shorthands=off,".$ar["babel"]."]{babel}";  }
  else if ( array_key_exists ( "en",    $ar ) )  { $stuff = $stuff."\\usepackage[shorthands=off,english]{babel}";           }
  else                                           { $stuff = $stuff."\\usepackage[shorthands=off,english]{babel}";           }

  // MINTED
  $light = array ("manny", "rrt", "perldoc", "borland", "colorful", "murphy", "vs", "trac", "tango", "autumn", "bw", "emacs", "pastie", "friendly");
  $dark  = array ( "fruity", "vim", "native", "monokai");
  $mintedStyle = "emacs";
  // array key   "minted"  if present: adds package minted and uses style emacs
  //                       if present and has a value: uses that value as style for minted, provided the style is known

  if ( array_key_exists ("minted", $ar) ) {                                                       // if we have a minted attribute, include minted stuff
  //    if ( in_array ($ar["minted"], $light) ) { $style=$ar["minted"]; } else { $style = "emacs";}   // check if style is known. If it is not, use emacs as default
    if (isset($ar['minted']) && is_string($ar['minted']) && trim($ar['minted']) !== '') { $mintedStyle = $ar['minted']; }

    $mintedInit = "";

     if ( array_key_exists ("minted-linenos", $ar) ) { $mintedInit .= "\\initMintedLinenos";}  else {}
     if ( array_key_exists ("minted-box",     $ar) ) { $mintedInit .= "\\initMintedBox";}       else {}

    // no outputdir option: minted v3+ rejects it (error, exit code 1) and detects the output directory itself from -output-directory (TeX Live 2024+)
    // highlightmode=immediate: the default fastfirst mode typesets red <MINTED> placeholders when no cache index exists yet and highlights only at \end{document}, which would require a second run
    $stuff = $stuff . "\\usepackage[newfloat=true,cache,highlightmode=immediate]{minted}\\usemintedstyle{".$mintedStyle."}".$mintedInit;
  }


  // PREAMBLE
  // array key    "pa" if present and has contents
  //                   if contents starts with [[  and ends with ]] then use the string in between as reference to a Mediawiki parsifal template file
  $addPreamble = "";
  if ( array_key_exists ("pa", $ar) ) {
    if ( str_starts_with ( $ar["pa"], "[[") &&  str_ends_with ( $ar["pa"], "]]" ) ) {
      $name = substr  ($ar["pa"], 2, -2 );
      $configPage = "ParsifalMacro/$name";                                                            
      $title      = Title::newFromText( $configPage, NS_MEDIAWIKI );                            
      if ($title == null) { throw new Exception ("no template file $name found for Parsifal");}                                                         // signal the caller that we did not find a configuration page for this portlet
      $wikipage   = new WikiPage ($title);                                                        // get the WikiPage for that title
      if ($wikipage == null) { throw new Exception ("no wikipage $name found for Parsifal");}                                                      // signal the caller that we did not get a WikiPage
      $contentObject = $wikipage->getContent();                                                   // and obtain the content object for that

      if ($contentObject) { $contentText = ContentHandler::getContentText( $contentObject );     $addPreamble = extractPreContents ($contentText); }
      else { $addPreamble = "NO CONTENTOBJECT PREAMBLE FILE $name";}
    }   
  else { $addPreamble = $ar["pa"];}
  }

  // add some further stuff into the preamble
  // TODO: check if this really needs to go into the dynamic part
  $optional = <<<EOD
\\usepackage{environ}%         Needed for some additional definitions
\\usepackage{ocg-p}%

\\newcounter{optionals}
\\NewEnviron{opt}[1]{
  \\stepcounter{optionals}
  \\begin{ocg}{#1}{oxc\\theoptionals}{0}%  Argument is name.  Body is content. It is initially not visible.
  \\BODY%
  \\end{ocg}%
}
\\NewEnviron{OPT}[1]{%    capitalized: initially visible
  \\stepcounter{optionals}
  \\begin{ocg}{#1}{oxc\\theoptionals}{1}%  Argument is name.  Body is content. It is initially visible.
  \\BODY%
  \\end{ocg}%
}
EOD;


  // dynamically inject the definitions of \dref and of \durl, since we here (in PHP) have the required paths accessible more easily than from LaTeX
  $urlStuff  = "\\newcommand{\dref}[2]{ \\StrSubstitute{#1}{ }{_}[\\temp]\\href{".   $wgServer.$wgScriptPath . "/index.php/"."\\temp}{#2}}";
  $urlStuff2 = "\\newcommand{\durl}[1]{ \\StrSubstitute{#1}{ }{_}[\\temp]\\href{".   $wgServer.$wgScriptPath . "/index.php/"."\\temp}{#1}}";

  $urlStuff  = "\\newcommand{\dref}[2]{ \\StrSubstitute{#1}{ }{_}[\\temp]\\href{".   $wgServer.$wgScriptPath . "/index.php?title="."\\temp}{#2}}";
  $urlStuff2 = "\\newcommand{\durl}[1]{ \\StrSubstitute{#1}{ }{_}[\\temp]\\href{".   $wgServer.$wgScriptPath . "/index.php?title="."\\temp}{#1}}";

  return $stuff . $urlStuff. $urlStuff2 . $optional . $addPreamble;
}






/* generate tex code to be placed after the preamble (ie. after \begin{document}) but before the true content
 * This code portion also conrtols the substitution process
 */
private static function generateBeforeContentStuff ($ar, $tag, $insertedContent) {
  $stuff    = "";  // collects what we are going to return 
  $variants = "";
  
  // implement size related attributes
  $size="15cm";
  if ( array_key_exists ( "wide", $ar ) ) { $size="25cm";}
  if ( array_key_exists ( "slim", $ar ) ) { $size="5cm";}
  if ( array_key_exists ( "width", $ar) ) { $size=$ar["width"];}

  $margin="0cm";
  if ( array_key_exists ( "margin", $ar) ) { $margin=$ar["margin"];}

  $config = "\\standaloneconfig{margin=".$margin."}"; // need to override the standalone documentclass option of the template

  // implement variant related properties
  if ( array_key_exists ( "number-of-instance", $ar ) ) { 
    $variants = "\\gdef\\numberOfInstance{" . $ar["number-of-instance"] . "}";
  } else { 
    $variants = "\\gdef\\numberOfInstance{0}";
  }

  # CAVE: confusion between tex { } and php { } should be avoided !
  // minipage is used to hold the page width stable. without it we also get some indentation artifacts with enumitem.


/*
//     Package fvextra Warning: csquotes should be loaded after fvextra

// Package newfloat Info: Unsupported document class, or \@chapter
(newfloat) was already redefined by another package.

xelatex complains:   Error: Control sequence \not= already defined.

Package unicode-math Warning: I'm going to overwrite the following commands
(unicode-math) from the `mathtools' package:
(unicode-math)
(unicode-math) \dblcolon, \coloneqq, \Coloneqq, \eqqcolon.
(unicode-math)
(unicode-math)
(unicode-math) Note that since I won't overwrite the other
(unicode-math) colon-like commands, using them will lead to
(unicode-math) inconsistencies.



*/



// TODO: ALSO: the connection between the tags and the compilation modes is not yet fully understood as shows the example of beamer
  switch ($tag) {  // TODO: this should be dependent on the compilation mode most likely
    case "amsmath":   $stuff = $config."\\begin{document}"."\\begin{minipage}[]{".$size."}\\myInitialize\\relax ". $insertedContent ."\\end{minipage}\\end{document}"; break;
    case "tex":       $stuff = $insertedContent ; break;
    case "xelatex":     // TODO: not good apporach.   right now we need xelate in here as it need a begin end document wrapper as ell. mabye it need sthe same as amsmath???


      // $stuff = "\\usepackage{fontspec}\\setmonofont{FreeMono}". "\\begin{document} ". $insertedContent."\\end{document}";  // not found in my installation TODO: fix ?!?

// package fontspec provides a unique interface to OpenType, TrueType, and AAT fonts. It only works in xelatex and lualatex, it does not work in pdflatex
// package unicode-math prevents error "too many symbolfonts declared in xelatex. It only works in xelatex and lualatex, it does not work in pdflatex

  //$setMonoFont = "\\setmonofont{FreeMono.otf}[BoldFont= FreeMonoBold.otf,ItalicFont=FreeMonoOblique.otf,BoldItalicFont=FreeMonoBoldOblique.otf]"; // WORKS, but does a font replacement and does not really look good
$setMonoFont ="\\setmonofont{FreeMono}";

    $stuff = "\\usepackage{fontspec}\\usepackage{unicode-math}".$setMonoFont."\\begin{document} ". $insertedContent."\\end{document}"; // TODO: only temporary test workaround


   break;




    case "beamer":    $stuff = "\\begin{document} ". $insertedContent."\\end{document}"; break;
  }


  $stuff = $variants . $stuff;
  return $stuff;

}



// TODO: below we currently generate the tex file every time even if it would have existed. that could be optimized away possibly...  using proper hashes and cache keys 

/** Functions:
 *    (1) Determine hash code of content 
 *    (2) If no TeX file is there, build one
 *
 *    $rawContent          string containing latex content
 *    $tag                 string with tagname of the xml tag
 *    $mode                the TeXCompilationMode controlling how we compose the tex file to be compiled
                              pc_latex
                              pc_pdflatex

 *    $ar                  array of key => value form with the attributes
 *    $fc                 if true:   add a comment requesting the specific precompiled format file
 *                            false:  do not add comment, assume that we are using a command line format specification or not format at all 
 */

// TODO: This can throw (by assertion ASSERT_FILE) and all callers should be equipped of handling this with a reasonable wiki page instead of a ascii vomit only.

public static function generateTex ( string $rawContent, string $tag, TeXCompilationMode $mode, $ar = array(), $fc = true, $parserPreamble="" ) : string {
  $VERBOSE               = false;
  $CACHE_PATH            = CACHE_PATH;

  if ($VERBOSE) {TeXProcessor::debugLog ("generateTex: attribute array is: ".print_r ($ar, true). "\n");}

  // CALCULATE the hash
  ksort($ar);                                                      // sort array of keys, in place, so that the hash becomes independent of the sequence 
  $stringAr = print_r ($ar, true);                         // go from php array to a full string representation
  $hash     = md5 ($tag.$stringAr.$rawContent);                   // derive a unique file name - need dependency on tag, content and attributes as all of this has impact on looks.
  // the <preamble> of the page affects the looks as well; only mixed in when present, so hashes (and cached renders) of snippets without preamble stay unchanged
  if ($parserPreamble !== "") { $hash = md5 ($hash . "\0preamble\0" . $parserPreamble); }
  
  $templateName = array_key_exists ("template", $ar) ? $ar["template"] : $tag;    // name of the template is the name of the tag unless overridden by the attribute template


  $resultFile = "$CACHE_PATH{$hash}_".$mode->value.".tex";                // name of the result file which will be fed into the respective tex processor

  if ( $mode->isPrecompiled() ) {                                         // the mode is using precompilation
    
    $fmt        = $mode->getFormatPath() . $templateName;                          // format file name without extension .fmt; path from the mode already ends in a slash // TODO: $tag really????
    // TODO: reconstrct must be adjusted as well: we should not precompile every template under every compilation mode as not every template will work on every compilation mode

    if (!file_exists ("$fmt.fmt")) { Parsifal::reconstructFormat ("ParsifalTemplate/$templateName");}
    ASSERT_FILE ("$fmt.fmt");
  
    $markerStart = "\\typeout{" . ERROR_PARSER_START . "}";  // marker which helps the error parser in the log file detect the beginning of the wiki submitted content
    $markerEnd   = "\\typeout{" . ERROR_PARSER_END   . "}";  // marker which helps the error parser in the log file detect the end of the wiki submitted content

    $text =    "%&$fmt\n"                                                                                               // precompilation directive
                 . "%%% generateEndPreambleStuff\n " . TeXGenerator::dynamicPreamble ($ar, $tag)              // dynamically generated preamble stuff
                 . $parserPreamble                                                                                      // additionally generated preamble coming from the parser (eg: per page preamble)
                 . "%%% generateBeforecontentStuff\n " . TeXGenerator::generateBeforeContentStuff ($ar, $tag, $markerStart . $rawContent . $markerEnd);
      
  }
  else { $text = $rawContent; }                                                               // the mode is not using precompilation but is raw

  if ($VERBOSE) {TeXProcessor::debugLog ("generateTex: found fmt=$fmt  resultFile=$resultFile \n");  }

  // write the tex file
  if ( $fileObject = fopen( $resultFile, 'w') ) { fwrite($fileObject, $text);  fclose($fileObject); } else { throw new Exception ("generateTex: error writing result file $resultFile " ); }

  return $hash;
}


}