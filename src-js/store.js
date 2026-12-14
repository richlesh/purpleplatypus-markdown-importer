import { createReduxStore, register } from '@wordpress/data';

/** Which modal is open, and a counter that tells panels to refresh their status. */
const store = createReduxStore( 'ppmd/ui', {
	reducer( state = { modal: null, rev: 0 }, action ) {
		switch ( action.type ) {
			case 'OPEN':
				return { ...state, modal: action.modal };
			case 'CLOSE':
				return { ...state, modal: null };
			case 'BUMP':
				return { ...state, rev: state.rev + 1 };
			default:
				return state;
		}
	},
	actions: {
		open: ( modal ) => ( { type: 'OPEN', modal } ),
		close: () => ( { type: 'CLOSE' } ),
		bump: () => ( { type: 'BUMP' } ),
	},
	selectors: {
		getModal: ( state ) => state.modal,
		getRev: ( state ) => state.rev,
	},
} );

register( store );
export const uiStore = store;
