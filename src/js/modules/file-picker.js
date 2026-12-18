/**
 * Styled file inputs (partials/file-picker.php): show the chosen file, accept a dropped one.
 * The native input stays in the page, so forms and keyboard use work as before.
 */
const FilePickerModule = {
	init() {
		document
			.querySelectorAll( '.rsl-ie-file-picker' )
			.forEach( ( picker ) => this.bind( picker ) );
	},

	/**
	 * Show the file of an input, or the empty state. Call it after clearing the input in code.
	 *
	 * @param {HTMLInputElement|null} input File input inside a picker.
	 */
	refresh( input ) {
		const picker = input && input.closest( '.rsl-ie-file-picker' );
		if ( ! picker ) {
			return;
		}
		const file = input.files && input.files[ 0 ];
		picker.classList.toggle( 'has-file', !! file );
		picker.querySelector( '.rsl-ie-file-picker-name' ).textContent = file
			? file.name
			: '';
		picker.querySelector( '.rsl-ie-file-picker-size' ).textContent = file
			? this.size( file.size )
			: '';
	},

	/**
	 * Readable file size.
	 *
	 * @param {number} bytes Size in bytes.
	 * @return {string} Size.
	 */
	size( bytes ) {
		if ( bytes < 1024 ) {
			return `${ bytes } B`;
		}
		return bytes < 1048576
			? `${ ( bytes / 1024 ).toFixed( 1 ) } KB`
			: `${ ( bytes / 1048576 ).toFixed( 1 ) } MB`;
	},

	/**
	 * Events of one picker.
	 *
	 * @param {HTMLElement} picker Picker label.
	 */
	bind( picker ) {
		const input = picker.querySelector( 'input[type="file"]' );
		if ( ! input ) {
			return;
		}
		// The browser may restore the chosen file after "Back".
		this.refresh( input );
		input.addEventListener( 'change', () => this.refresh( input ) );

		[ 'dragenter', 'dragover' ].forEach( ( type ) =>
			picker.addEventListener( type, ( event ) => {
				event.preventDefault();
				picker.classList.add( 'is-dragover' );
			} )
		);
		picker.addEventListener( 'dragleave', ( event ) => {
			if ( ! picker.contains( event.relatedTarget ) ) {
				picker.classList.remove( 'is-dragover' );
			}
		} );
		picker.addEventListener( 'drop', ( event ) => {
			event.preventDefault();
			picker.classList.remove( 'is-dragover' );
			const files = event.dataTransfer && event.dataTransfer.files;
			if ( input.disabled || ! files || ! files.length ) {
				return;
			}
			// One file only, also when several are dropped.
			const one = new DataTransfer();
			one.items.add( files[ 0 ] );
			input.files = one.files;
			input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
	},
};

export default FilePickerModule;
