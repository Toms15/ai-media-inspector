import { request } from '@playwright/test';

/**
 * Logs in as the wp-env administrator once and stores the session for all tests.
 *
 * @param {import('@playwright/test').FullConfig} config Playwright config.
 */
export default async function globalSetup( config ) {
	const { baseURL, storageState } = config.projects[ 0 ].use;
	const context = await request.newContext( { baseURL } );

	await context.get( '/wp-login.php' );
	const response = await context.post( '/wp-login.php', {
		form: { log: 'admin', pwd: 'password', testcookie: '1', redirect_to: '/wp-admin/' },
	} );

	const { cookies } = await context.storageState();
	if ( ! response.ok() || ! cookies.some( ( cookie ) => cookie.name.startsWith( 'wordpress_logged_in_' ) ) ) {
		throw new Error( `Logging in to ${ baseURL } as admin failed (HTTP ${ response.status() }).` );
	}

	await context.storageState( { path: storageState } );
	await context.dispose();
}
