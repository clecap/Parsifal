<?php

/**
 * The TeXCompilationMode controls how we compose the tex file to be compiled from the <source>
 * especially regarding the manner how precompiled preambles are added
      PC_LATEX      combine with a precompiled version of the template to be used in the latex processor
      PC_PDFLATEX   combine with a precompiled version of the template to be used in the pdflatex processor
      PC_XELATEX    combine with a precompiled version of the template to be used in the xelatex processor
      LATEX         combine with a template but without assuming precompilation, to be used with latex processor
      PDFLATEX      combine with a template but without assuming precompilation, to be used with pdflatex processor
      XELATEX       combine with a template but without assuming precompilation, to be used with xelatex processor
      RAW           do not combine with any precompile or not precompiled template at all, use the raw user input
 * 
 */
enum TeXCompilationMode: string {
  case PC_LATEX      = 'pc_latex';
  case PC_PDFLATEX   = 'pc_pdflatex';
  case PC_XELATEX    = 'pc_xelatex';
  case PC_LUALATEX   = 'pc-Lualatex';
  case LATEX         = 'latex';
  case PDFLATEX      = 'pdflatex';
  case XELATEX       = 'xelatex';  
  case LUALATEX      = 'lualatex';
  case RAW           = 'raw';

  /**
   * Returns the shell command (binary plus options) used to compile a TeX file in this mode.
   * Constants LATEX_COMMAND and PDFLATEX_COMMAND are defined in config/config.php; XELATEX_COMMAND is not yet defined there.
   *
   * @return string command prefix; the caller appends further options and the TeX file name
   */
  public function getCommand () : string {
    return match ($this) {                                // match throws UnhandledMatchError if a case is missing
      self::PC_LATEX     => LATEX_COMMAND,                 // precompiled preamble, latex processor
      self::PC_PDFLATEX  => PDFLATEX_COMMAND,              // precompiled preamble, pdflatex processor
      self::PC_XELATEX   => XELATEX_COMMAND,               // precompiled preamble, xelatex processor  
      self::PC_LUALATEX  => LUALATEX_COMMAND,               // precompiled preamble, lualatex processor        
      self::LATEX        => LATEX_COMMAND,                 // template without precompilation, latex processor
      self::PDFLATEX     => PDFLATEX_COMMAND,              // template without precompilation, pdflatex processor
      self::XELATEX      => XELATEX_COMMAND,               // template without precompilation, xelatex processor  
      self::RAW          => TEX_COMMAND,                   // raw user input without template
    };
  }



// returns the string name of the base format for precompilation
  public function getBaseFormat () : string {
    return match ($this) {                                // match throws UnhandledMatchError if a case is missing
      self::PC_LATEX    => "latex",                 
      self::PC_PDFLATEX => "pdflatex",         
      self::PC_XELATEX  => "xelatex",
      self::PC_LUALATEX => "lualatex",
      self::LATEX       => "",                 
      self::PDFLATEX    => "",             
      self::XELATEX     => "",               
      self::RAW         => "",
    };
  }


// returns the path where the formats can be found
  public function getFormatPath () : string {
    return match ($this) {                                // match throws UnhandledMatchError if a case is missing
  //    self::PC_LATEX    => __DIR__."/../formats_latex/",                 
  //    self::PC_PDFLATEX => __DIR__."/../formats_pdflatex/",         
  //    self::PC_XELATEX  => __DIR__."/../formats_xelatex/",      
  //    self::PC_LUALATEX  => __DIR__."/../formats_lualatex/",     

      self::PC_LATEX     => __DIR__."/../precompiled/latex/",                 
      self::PC_PDFLATEX  => __DIR__."/../precompiled/pdflatex/",         
      self::PC_XELATEX   => __DIR__."/../precompiled/xelatex/",      
      self::PC_LUALATEX  => __DIR__."/../precompiled/lualatex/",      

      self::LATEX       => "",                 
      self::PDFLATEX    => "",             
      self::XELATEX     => "", 
      self::LUALATEX     => "",                          
      self::RAW         => "",
    };
  }

  /**
   * Tells whether this mode combines the source with a precompiled format file (.fmt) of the template.
   *
   * @return bool true for the PC_* modes, false for modes without precompilation
   */
  public function isPrecompiled () : bool {
    return match ($this) {                                // match throws UnhandledMatchError if a case is missing
      self::PC_LATEX, self::PC_PDFLATEX, self::PC_XELATEX => true,           // precompiled preamble
      self::LATEX, self::PDFLATEX, self::XELATEX, self::RAW => false,        // template without precompilation, or no template at all
    };
  }



  

}