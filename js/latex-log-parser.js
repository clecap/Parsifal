// Overleaf log parser, translated from TypeScript to plain JavaScript
// https://github.com/overleaf/overleaf/blob/main/services/web/frontend/js/ide/log-parser/latex-log-parser.ts
//

// Define some constants
const LOG_WRAP_LIMIT = 79
const LATEX_WARNING_REGEX = /^LaTeX(?:3| Font)? Warning: (.*)$/
const HBOX_WARNING_REGEX = /^(Over|Under)full \\(v|h)box/
const PACKAGE_WARNING_REGEX = /^((?:Package|Class|Module) \b.+\b Warning:.*)$/
const LINES_REGEX = /lines? ([0-9]+)/                                // used to parse the line number from common latex warnings
const PACKAGE_REGEX = /^(?:Package|Class|Module) (\b.+\b) Warning/   // used to parse the package name from the package warnings
const FILE_LINE_ERROR_REGEX = /^([./].*):(\d+): (.*)/

// Parser states
const STATE = {
  NORMAL: 0,
  ERROR: 1,
}

/**
 * @typedef {Object} LatexParserOptions
 * @property {RegExp[]} [fileBaseNames]    - patterns for file base names
 * @property {boolean} [ignoreDuplicates]  - drop entries with identical raw text
 */

/**
 * @typedef {Object} LatexLogEntry
 * @property {string|number|null} line
 * @property {string|undefined} file
 * @property {'error'|'warning'|'typesetting'} level
 * @property {string} message
 * @property {string} [content]
 * @property {string} raw
 * @property {string} [ruleId]
 * @property {string[]} [contentDetails]
 * @property {string} [command]
 * @property {boolean} [suppressed]
 */

/**
 * @typedef {Object} File
 * @property {string} path
 * @property {File[]} files
 */

/**
 * @typedef {Object} ParseResult
 * @property {LatexLogEntry[]} all
 * @property {LatexLogEntry[]} errors
 * @property {LatexLogEntry[]} warnings
 * @property {LatexLogEntry[]} typesetting
 * @property {File[]} files
 * @property {number} [durationMs]  - time taken by parse(), in milliseconds (local addition, not in the Overleaf original)
 */

/** Parser for LaTeX log files, producing errors, warnings and typesetting issues. */
export default class LatexParser {

  /**
   * Create a parser for the given log text.
   * @param {string} text                   - the complete LaTeX log
   * @param {LatexParserOptions} [options]  - parser options
   */
  constructor (text, options = {}) {
    this.state = STATE.NORMAL
    this.fileBaseNames = options.fileBaseNames || [/compiles/, /\/usr\/local/]
    this.ignoreDuplicates = options.ignoreDuplicates
    this.data = []                                      /** @type {LatexLogEntry[]} */
    this.fileStack = []                                 /** @type {File[]} */
    this.currentFileList = this.rootFileList = []       /** @type {File[]} */
    this.openParens = 0
    this.latexWarningRegex = LATEX_WARNING_REGEX
    this.packageWarningRegex = PACKAGE_WARNING_REGEX
    this.packageRegex = PACKAGE_REGEX
    this.currentLine = ''
    this.currentFilePath = undefined                    /** @type {string|undefined} */
    this.currentError = undefined                       /** @type {LatexLogEntry|undefined} */
    this.log = new LogText(text)
  }

  /**
   * Parse the complete log.
   * @returns {ParseResult}
   */
  parse () {
    const startTime = performance.now()                     // start of the duration measurement
    let nextLine
    while ((nextLine = this.log.nextLine()) !== false) {    // iterate over all log lines
      this.currentLine = nextLine
      if (this.state === STATE.NORMAL) {                     // classify the current line
        if (this.currentLineIsError()) {
          this.state = STATE.ERROR
          this.currentError = { line: null, file: this.currentFilePath, level: 'error', message: this.currentLine.slice(2), content: '', raw: this.currentLine + '\n' }
        } else if (this.currentLineIsFileLineError()) {
          this.state = STATE.ERROR
          this.parseFileLineError()
        } else if (this.currentLineIsRunawayArgument()) {
          this.parseRunawayArgumentError()
        } else if (this.currentLineIsWarning()) {
          this.parseSingleWarningLine(this.latexWarningRegex)
        } else if (this.currentLineIsHboxWarning()) {
          this.parseHboxLine()
        } else if (this.currentLineIsPackageWarning()) {
          this.parseMultipleWarningLine()
        } else {
          this.parseParensForFilenames()
        }
      }
      if (this.state === STATE.ERROR) {                      // collect the context of an error
        if (!this.currentError) { throw new Error('LatexParser Error: currentError is undefined') }
        this.currentError.content += this.log.linesUpToNextMatchingLine(/^l\.[0-9]+/).join('\n')
        this.currentError.content += '\n'
        this.currentError.content += this.log.linesUpToNextWhitespaceLine(true).join('\n')
        this.currentError.content += '\n'
        this.currentError.content += this.log.linesUpToNextWhitespaceLine(true).join('\n')
        this.currentError.raw += this.currentError.content
        const lineNo = this.currentError.raw.match(/l\.([0-9]+)/)
        if (lineNo && this.currentError.line === null) { this.currentError.line = parseInt(lineNo[1], 10) }
        this.data.push(this.currentError)
        this.state = STATE.NORMAL
      }
    }
    const result = this.postProcess(this.data)
    result.durationMs = performance.now() - startTime       // parsing duration in milliseconds, including post-processing
    return result
  }

  /**
   * Check whether the current line starts a TeX error.
   * @returns {boolean}
   */
  currentLineIsError () {
    return (this.currentLine[0] === '!' && this.currentLine !== '!  ==> Fatal error occurred, no output PDF file produced!')
  }

  /**
   * Check whether the current line is a file:line:error style error.
   * @returns {boolean}
   */
  currentLineIsFileLineError () {
    return FILE_LINE_ERROR_REGEX.test(this.currentLine)
  }

  /**
   * Check whether the current line starts a runaway argument error.
   * @returns {RegExpMatchArray|null}
   */
  currentLineIsRunawayArgument () {
    return this.currentLine.match(/^Runaway argument/)
  }

  /**
   * Check whether the current line is a LaTeX warning.
   * @returns {boolean}
   */
  currentLineIsWarning () {
    return !!this.currentLine.match(this.latexWarningRegex)
  }

  /**
   * Check whether the current line is a package warning.
   * @returns {boolean}
   */
  currentLineIsPackageWarning () {
    return !!this.currentLine.match(this.packageWarningRegex)
  }

  /**
   * Check whether the current line is an over/underfull box warning.
   * @returns {boolean}
   */
  currentLineIsHboxWarning () {
    return !!this.currentLine.match(HBOX_WARNING_REGEX)
  }

  /** Parse a file:line:error style error into currentError. */
  parseFileLineError () {
    const result = this.currentLine.match(FILE_LINE_ERROR_REGEX)
    if (!result) { throw new Error('LatexParser Error: Unable to extract error from line.') }
    this.currentError = { line: result[2], file: result[1], level: 'error', message: result[3], content: '', raw: this.currentLine + '\n' }
  }

  /**
   * Parse a runaway argument error and store it.
   * @returns {number} new length of the data array
   */
  parseRunawayArgumentError () {
    this.currentError = { line: null, file: this.currentFilePath, level: 'error', message: this.currentLine, content: '', raw: this.currentLine + '\n' }
    this.currentError.content += this.log.linesUpToNextWhitespaceLine().join('\n')   // collect the context
    this.currentError.content += '\n'
    this.currentError.content += this.log.linesUpToNextWhitespaceLine().join('\n')
    this.currentError.raw += this.currentError.content
    const lineNo = this.currentError.raw.match(/l\.([0-9]+)/)                        // extract the line number, if any
    if (lineNo) { this.currentError.line = parseInt(lineNo[1], 10) }
    return this.data.push(this.currentError)
  }

  /**
   * Parse a single-line warning and store it.
   * @param {RegExp} prefixRegex - regex whose first group captures the warning text
   */
  parseSingleWarningLine (prefixRegex) {
    const warningMatch = this.currentLine.match(prefixRegex)
    if (!warningMatch) { return }
    const warning = warningMatch[1]
    const lineMatch = warning.match(LINES_REGEX)
    const line = lineMatch ? parseInt(lineMatch[1], 10) : null
    this.data.push({ line, file: this.currentFilePath, level: 'warning', message: warning, raw: warning })
  }

  /** Parse a (possibly multi-line) package warning and store it. */
  parseMultipleWarningLine () {
    let warningMatch = this.currentLine.match(this.packageWarningRegex)   // some package warnings are multiple lines, parse the first line
    if (!warningMatch) { return }                                         // something strange happened, return early
    const warningLines = [warningMatch[1]]
    let lineMatch = this.currentLine.match(LINES_REGEX)
    let line = lineMatch ? parseInt(lineMatch[1], 10) : null
    const packageMatch = this.currentLine.match(this.packageRegex)
    if (!packageMatch) { throw new Error('LatexParser Error: Unable to extract package name from warning.') }
    const packageName = packageMatch[1]
    const prefixRegex = new RegExp('(?:\\(' + packageName + '\\))*[\\s]*(.*)', 'i')   // get rid of the unnecessary (packagename) prefix in most multi-line warnings

    // After every warning message there's a blank line, let's use it
    let currentLine
    while ((currentLine = this.log.nextLine())) {
      this.currentLine = currentLine
      lineMatch = this.currentLine.match(LINES_REGEX)
      line = lineMatch ? parseInt(lineMatch[1], 10) : line
      warningMatch = this.currentLine.match(prefixRegex)
      if (!warningMatch) { throw new Error('LatexParser Error: Unable to extract warning message.') }
      warningLines.push(warningMatch[1])
    }
    const rawMessage = warningLines.join(' ')
    this.data.push({ line, file: this.currentFilePath, level: 'warning', message: rawMessage, raw: rawMessage })
  }

  /** Parse an over/underfull box warning and store it. */
  parseHboxLine () {
    const lineMatch = this.currentLine.match(LINES_REGEX)
    const line = lineMatch ? parseInt(lineMatch[1], 10) : null
    this.data.push({ line, file: this.currentFilePath, level: 'typesetting', message: this.currentLine, raw: this.currentLine })
  }

  /** Check if we're entering or leaving a new file in this line (recursively processes the whole line). */
  parseParensForFilenames () {
    const pos = this.currentLine.search(/[()]/)
    if (pos !== -1) {
      const token = this.currentLine[pos]
      this.currentLine = this.currentLine.slice(pos + 1)
      if (token === '(') {                              // possibly entering a file
        const filePath = this.consumeFilePath()
        if (filePath) {
          this.currentFilePath = filePath
          const newFile = { path: filePath, files: [] }
          this.fileStack.push(newFile)
          this.currentFileList.push(newFile)
          this.currentFileList = newFile.files
        } else {
          this.openParens++
        }
      } else if (token === ')') {                       // possibly leaving a file
        if (this.openParens > 0) {
          this.openParens--
        } else {
          if (this.fileStack.length > 1) {
            this.fileStack.pop()
            const previousFile = this.fileStack[this.fileStack.length - 1]
            this.currentFilePath = previousFile.path
            this.currentFileList = previousFile.files
          }
        }
      }
      // else: something has gone wrong but all we can do now is ignore it :(
      this.parseParensForFilenames()                    // process the rest of the line
    }
  }

  /**
   * Try to consume a file path from the start of currentLine (crude heuristic).
   * @returns {string|false} the file path, or false if the line does not start with one
   */
  consumeFilePath () {
    if (!this.currentLine.match(/^\/?([^ ()\\]+\/)+/)) { return false }   // a file path must have at least one / before any '(', ')' or '\'

    let endOfFilePath = this.currentLine.search(/[ ()\\]/)                 // a file may not contain a '(', ')' or '\'

    // Handle the case where there is a space in a filename
    while (endOfFilePath !== -1 && this.currentLine[endOfFilePath] === ' ') {
      const partialPath = this.currentLine.slice(0, endOfFilePath)
      if (/\.\w+$/.test(partialPath)) { break }                           // matching done if the space is preceded by a file extension (e.g. ".tex")
      const remainingPath = this.currentLine.slice(endOfFilePath + 1)     // advance to next space or ) or end of line
      if (/^\s*["()[\]]/.test(remainingPath)) { break }                   // matching done if current path is followed by any of "()[]
      const nextEndOfPath = remainingPath.search(/[ "()[\]]/)
      if (nextEndOfPath === -1) {
        endOfFilePath = -1
      } else {
        endOfFilePath += nextEndOfPath + 1
      }
    }

    // Cut the path off the current line
    let path
    if (endOfFilePath === -1) {
      path = this.currentLine
      this.currentLine = ''
    } else {
      path = this.currentLine.slice(0, endOfFilePath)
      this.currentLine = this.currentLine.slice(endOfFilePath)
    }
    return path
  }

  /**
   * Sort entries by level and optionally remove duplicates.
   * @param {LatexLogEntry[]} data - the raw parsed entries
   * @returns {ParseResult}
   */
  postProcess (data) {
    const all = []
    const errorsByLevel = { error: [], warning: [], typesetting: [] }
    const hashes = new Set()

    const hashEntry = entry => entry.raw   // identify an entry by its raw text

    // Distribute entries, skipping duplicates if requested
    data.forEach(item => {
      const hash = hashEntry(item)
      if (this.ignoreDuplicates && hashes.has(hash)) { return }
      errorsByLevel[item.level]?.push(item)
      all.push(item)
      hashes.add(hash)
    })

    return { errors: errorsByLevel.error, warnings: errorsByLevel.warning, typesetting: errorsByLevel.typesetting, all, files: this.rootFileList }
  }
}

/** Line-oriented access to a log text, with wrapped lines rejoined. */
class LogText {

  /**
   * Split the text into lines and unwrap lines wrapped by TeX.
   * @param {string} text - the complete log
   */
  constructor (text) {
    this.text = text.replace(/(\r\n)|\r/g, '\n')
    const wrappedLines = this.text.split('\n')   // join any lines which look like they have wrapped
    this.lines = [wrappedLines[0]]

    for (let i = 1; i < wrappedLines.length; i++) {
      // If the previous line is as long as the wrap limit then append this line to it.
      // Some lines end with ... when LaTeX knows it's hit the limit; these shouldn't be wrapped.
      // If the next line looks like it could be an error (i.e. start with a !), do not unwrap the line.
      const prevLine = wrappedLines[i - 1]
      const currentLine = wrappedLines[i]
      if (prevLine.length === LOG_WRAP_LIMIT && prevLine.slice(-3) !== '...' && currentLine.charAt(0) !== '!') {
        this.lines[this.lines.length - 1] += currentLine
      } else {
        this.lines.push(currentLine)
      }
    }
    this.row = 0
  }

  /**
   * Advance to the next line.
   * @returns {string|false} the next line, or false at end of log
   */
  nextLine () {
    this.row++
    if (this.row >= this.lines.length) {
      return false
    } else {
      return this.lines[this.row]
    }
  }

  /** Step back one line. */
  rewindLine () {
    this.row--
  }

  /**
   * Collect lines up to and including the next blank line.
   * @param {boolean} [stopAtError=false] - stop before a line starting with "! "
   * @returns {string[]}
   */
  linesUpToNextWhitespaceLine (stopAtError = false) {
    return this.linesUpToNextMatchingLine(/^ *$/, stopAtError)
  }

  /**
   * Collect lines up to and including the next line matching a regex.
   * @param {RegExp} match                - regex terminating the collection
   * @param {boolean} [stopAtError=false] - stop before a line starting with "! "
   * @returns {string[]}
   */
  linesUpToNextMatchingLine (match, stopAtError = false) {
    const lines = []
    while (true) {
      const nextLine = this.nextLine()
      if (nextLine === false) { break }                                         // end of log
      if (stopAtError && nextLine.match(/^! /)) { this.rewindLine(); break }    // leave the error line for the caller
      lines.push(nextLine)
      if (nextLine.match(match)) { break }
    }
    return lines
  }
}
