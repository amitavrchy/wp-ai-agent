import { createRoot, useEffect, useState } from '@wordpress/element';
import { Button, Notice, SelectControl, Spinner, TabPanel, TextareaControl, TextControl, ToggleControl } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import './style.css';

const api = ( path, options = {} ) => apiFetch( { path: '/wp-ai-agent/v1' + path, ...options } );

function Diff( { text } ) {
	if ( ! text ) {
		return null;
	}
	return (
		<pre className="wpaa-diff">
			{ text.split( '\n' ).map( ( line, index ) => {
				let cls = '';
				if ( line.startsWith( '+' ) && ! line.startsWith( '+++' ) ) {
					cls = 'wpaa-add';
				} else if ( line.startsWith( '-' ) && ! line.startsWith( '---' ) ) {
					cls = 'wpaa-del';
				}
				return (
					<div className={ cls } key={ index }>
						{ line || ' ' }
					</div>
				);
			} ) }
		</pre>
	);
}

function ChangeCard( { change, onDone } ) {
	const [ busy, setBusy ] = useState( false );
	const [ note, setNote ] = useState( '' );
	const [ confirmRewrite, setConfirmRewrite ] = useState( false );
	if ( ! change ) {
		return null;
	}
	const pending = change.status === 'pending';

	const act = async ( action ) => {
		setBusy( true );
		setNote( '' );
		try {
			const result = await api( '/changes/' + change.id + '/' + action, {
				method: 'POST',
				data: action === 'approve' ? { confirm_rewrite: confirmRewrite } : {},
			} );
			setNote( result.message || '' );
			onDone( result );
		} catch ( error ) {
			setNote( error.message );
		}
		setBusy( false );
	};

	return (
		<div className="wpaa-change">
			<strong>{ change.title }</strong>
			<p className="wpaa-note">
				{ change.summary } { __( 'Approach:', 'wp-ai-agent' ) } { change.rung }. { __( 'Status:', 'wp-ai-agent' ) } { change.status }.
			</p>
			<Diff text={ change.diff } />
			{ pending && change.needs_rewrite_confirm && (
				<ToggleControl
					label={ __( 'I confirm this replaces a whole third-party file. It is stored as a patch and re-applied after updates.', 'wp-ai-agent' ) }
					checked={ confirmRewrite }
					onChange={ setConfirmRewrite }
				/>
			) }
			{ pending && (
				<div className="wpaa-actions">
					<Button variant="primary" disabled={ busy || ( change.needs_rewrite_confirm && ! confirmRewrite ) } onClick={ () => act( 'approve' ) }>
						{ busy ? __( 'Checking the site…', 'wp-ai-agent' ) : __( 'Approve and apply', 'wp-ai-agent' ) }
					</Button>
					<Button variant="secondary" disabled={ busy } onClick={ () => act( 'reject' ) }>
						{ __( 'Reject', 'wp-ai-agent' ) }
					</Button>
				</div>
			) }
			{ note && <p>{ note }</p> }
			{ pending && (
				<p className="wpaa-note">
					{ __( 'Approving takes a backup, checks PHP, then requests the front end and wp-admin. If either errors, the change is undone.', 'wp-ai-agent' ) }
				</p>
			) }
		</div>
	);
}

function Chat( { plugins } ) {
	const [ messages, setMessages ] = useState( [] );
	const [ text, setText ] = useState( '' );
	const [ preferred, setPreferred ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ live, setLive ] = useState( '' );

	const load = () => {
		api( '/chat' ).then( ( data ) => setMessages( data.messages || [] ) ).catch( ( e ) => setError( e.message ) );
	};
	useEffect( load, [] );

	const send = async () => {
		setBusy( true );
		setError( '' );
		setLive( '' );
		const root = window.wpAiAgent && window.wpAiAgent.root;
		const nonce = window.wpAiAgent && window.wpAiAgent.nonce;
		try {
			if ( root && nonce && window.fetch ) {
				const response = await window.fetch( root + '/chat/stream', {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': nonce,
					},
					body: JSON.stringify( { message: text, preferred_plugin: preferred } ),
				} );
				if ( ! response.ok || ! response.body ) {
					throw new Error( 'stream failed' );
				}
				const reader = response.body.getReader();
				const decoder = new TextDecoder();
				let buffer = '';
				let donePayload = null;
				while ( true ) {
					const chunk = await reader.read();
					if ( chunk.done ) {
						break;
					}
					buffer += decoder.decode( chunk.value, { stream: true } );
					const parts = buffer.split( '\n\n' );
					buffer = parts.pop();
					parts.forEach( ( part ) => {
						const lines = part.split( '\n' );
						let event = 'message';
						let data = '';
						lines.forEach( ( line ) => {
							if ( line.startsWith( 'event:' ) ) {
								event = line.slice( 6 ).trim();
							}
							if ( line.startsWith( 'data:' ) ) {
								data += line.slice( 5 ).trim();
							}
						} );
						if ( ! data ) {
							return;
						}
						const payload = JSON.parse( data );
						if ( event === 'token' ) {
							setLive( ( current ) => current + ( payload.text || '' ) );
						}
						if ( event === 'error' ) {
							throw new Error( payload.message || 'error' );
						}
						if ( event === 'done' ) {
							donePayload = payload;
						}
					} );
				}
				if ( donePayload && donePayload.messages ) {
					setMessages( donePayload.messages );
				} else {
					load();
				}
			} else {
				const data = await api( '/chat', {
					method: 'POST',
					data: { message: text, preferred_plugin: preferred },
				} );
				setMessages( data.messages || [] );
			}
			setText( '' );
			setLive( '' );
		} catch ( e ) {
			try {
				const data = await api( '/chat', {
					method: 'POST',
					data: { message: text, preferred_plugin: preferred },
				} );
				setText( '' );
				setLive( '' );
				setMessages( data.messages || [] );
			} catch ( fallback ) {
				setError( fallback.message || e.message );
			}
		}
		setBusy( false );
	};

	const options = [ { label: __( 'No preferred plugin', 'wp-ai-agent' ), value: '' } ].concat(
		( plugins || [] ).map( ( plugin ) => ( { label: plugin.name, value: plugin.file } ) )
	);

	return (
		<div className="wpaa-panel">
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<div className="wpaa-thread">
				{ messages.map( ( message ) => (
					<div className={ 'wpaa-msg wpaa-msg-' + message.role } key={ message.id }>
						<span className="wpaa-role">{ message.role }</span>
						<div>{ message.content }</div>
						{ message.change_set && (
							<ChangeCard change={ message.change_set } onDone={ load } />
						) }
					</div>
				) ) }
				{ live && (
					<div className="wpaa-msg wpaa-msg-assistant">
						<span className="wpaa-role">{ __( 'assistant', 'wp-ai-agent' ) }</span>
						<div>{ live }</div>
					</div>
				) }
				{ ! messages.length && ! live && <p className="wpaa-note">{ __( 'Ask for a change. Nothing is written until you approve a diff.', 'wp-ai-agent' ) }</p> }
			</div>
			<div className="wpaa-composer">
				<SelectControl label={ __( 'Prefer this plugin', 'wp-ai-agent' ) } value={ preferred } options={ options } onChange={ setPreferred } />
			</div>
			<div className="wpaa-composer">
				<TextareaControl
					className="wpaa-grow"
					label={ __( 'Request', 'wp-ai-agent' ) }
					value={ text }
					onChange={ setText }
					rows={ 3 }
				/>
				<Button variant="primary" disabled={ busy || ! text.trim() } onClick={ send }>
					{ busy ? <Spinner /> : __( 'Send', 'wp-ai-agent' ) }
				</Button>
			</div>
		</div>
	);
}

function Timeline() {
	const [ changes, setChanges ] = useState( [] );
	const [ audit, setAudit ] = useState( [] );
	const [ note, setNote ] = useState( '' );

	const load = () => {
		api( '/changes' ).then( ( data ) => setChanges( data.changes || [] ) );
		api( '/audit' ).then( ( data ) => setAudit( data.audit || [] ) );
	};
	useEffect( load, [] );

	const restore = async ( id ) => {
		setNote( '' );
		try {
			const result = await api( '/changes/' + id + '/restore', { method: 'POST' } );
			setNote( __( 'Restored. Later changes were undone.', 'wp-ai-agent' ) + ' ' + ( result.undone || 0 ) );
			load();
		} catch ( error ) {
			setNote( error.message );
		}
	};

	return (
		<div className="wpaa-panel">
			{ note && <p>{ note }</p> }
			{ changes.map( ( change ) => (
				<div className="wpaa-card" key={ change.id }>
					<div>
						<strong>#{ change.id } { change.title }</strong>
						<div className="wpaa-note">{ change.created_at } · { change.user } · { change.rung }</div>
					</div>
					<div className="wpaa-actions">
						<span className={ 'wpaa-status wpaa-status-' + change.status }>{ change.status }</span>
						{ change.status === 'applied' && (
							<Button variant="secondary" onClick={ () => restore( change.id ) }>
								{ __( 'Restore site to here', 'wp-ai-agent' ) }
							</Button>
						) }
					</div>
				</div>
			) ) }
			<h3>{ __( 'Audit log', 'wp-ai-agent' ) }</h3>
			<table className="wpaa-table">
				<thead>
					<tr>
						<th>{ __( 'When', 'wp-ai-agent' ) }</th>
						<th>{ __( 'Who', 'wp-ai-agent' ) }</th>
						<th>{ __( 'What', 'wp-ai-agent' ) }</th>
					</tr>
				</thead>
				<tbody>
					{ audit.map( ( row ) => (
						<tr key={ row.id }>
							<td>{ row.created_at }</td>
							<td>{ row.user }</td>
							<td>{ row.message }</td>
						</tr>
					) ) }
				</tbody>
			</table>
		</div>
	);
}

function Debug() {
	const [ data, setData ] = useState( null );
	const [ explanation, setExplanation ] = useState( '' );

	const load = () => api( '/debug' ).then( setData );
	useEffect( () => {
		load();
	}, [] );

	const explain = async ( id ) => {
		const result = await api( '/debug/explain', { method: 'POST', data: { id } } );
		setExplanation( result.explanation || '' );
	};

	if ( ! data ) {
		return <Spinner />;
	}

	return (
		<div className="wpaa-panel">
			<p className="wpaa-note">
				{ data.debug_mode
					? __( 'Debug mode is on. PHP fatals and admin console errors are captured.', 'wp-ai-agent' )
					: __( 'Turn on debug mode in Settings to capture admin console errors.', 'wp-ai-agent' ) }
			</p>
			{ explanation && <Notice status="info" isDismissible={ false }>{ explanation }</Notice> }
			{ ( data.errors || [] ).map( ( error ) => (
				<div className="wpaa-error" key={ error.id }>
					<p>
						<strong>{ error.source }</strong>
						{ error.agent_origin && <span className="wpaa-badge">{ __( 'From code this agent wrote', 'wp-ai-agent' ) }</span> }
					</p>
					<p>{ error.message }</p>
					<p className="wpaa-note">{ error.file }:{ error.line }</p>
					<Button variant="secondary" onClick={ () => explain( error.id ) }>{ __( 'Explain', 'wp-ai-agent' ) }</Button>
				</div>
			) ) }
			<h3>{ __( 'debug.log', 'wp-ai-agent' ) }</h3>
			<pre className="wpaa-diff">{ data.log_tail || __( 'No debug.log yet.', 'wp-ai-agent' ) }</pre>
		</div>
	);
}

function Settings( { boot, onSaved } ) {
	const settings = boot.settings || {};
	const [ provider, setProvider ] = useState( settings.provider || 'openai' );
	const [ model, setModel ] = useState( settings.model || '' );
	const [ apiKey, setApiKey ] = useState( '' );
	const [ baseUrl, setBaseUrl ] = useState( settings.custom_base_url || '' );
	const [ debugMode, setDebugMode ] = useState( !! settings.debug_mode );
	const [ language, setLanguage ] = useState( settings.chat_language || 'auto' );
	const [ healthPaths, setHealthPaths ] = useState( ( settings.health_paths || [] ).join( '\n' ) );
	const [ githubRepo, setGithubRepo ] = useState( settings.github_repo || '' );
	const [ githubToken, setGithubToken ] = useState( '' );
	const [ models, setModels ] = useState( [] );
	const [ usage, setUsage ] = useState( null );
	const [ note, setNote ] = useState( '' );

	useEffect( () => {
		api( '/models?provider=' + encodeURIComponent( provider ) ).then( ( data ) => setModels( data.models || [] ) ).catch( () => setModels( [] ) );
	}, [ provider ] );
	useEffect( () => {
		api( '/usage' ).then( setUsage );
	}, [] );

	const save = async () => {
		setNote( '' );
		try {
			await api( '/settings', {
				method: 'POST',
				data: {
					provider,
					model,
					custom_base_url: baseUrl,
					debug_mode: debugMode,
					api_key: apiKey,
					chat_language: language,
					health_paths: healthPaths,
					github_repo: githubRepo,
					github_token: githubToken,
				},
			} );
			setApiKey( '' );
			setNote( __( 'Saved. The key is encrypted and is not shown again.', 'wp-ai-agent' ) );
			onSaved();
		} catch ( error ) {
			setNote( error.message );
		}
	};

	const providerOptions = ( boot.providers || [] ).map( ( item ) => ( { label: item.label, value: item.id } ) );
	const modelOptions = models.length
		? models.map( ( item ) => ( { label: item.label, value: item.id } ) )
		: [ { label: model || __( 'Enter a model id', 'wp-ai-agent' ), value: model } ];

	return (
		<div className="wpaa-panel">
			{ note && <Notice status="success" isDismissible={ false }>{ note }</Notice> }
			<SelectControl label={ __( 'Provider', 'wp-ai-agent' ) } value={ provider } options={ providerOptions } onChange={ setProvider } />
			{ provider === 'wordpress' && (
				<p className="wpaa-note">{ __( 'Uses the WordPress 7.0 AI Client. Keys stay in Settings → Connectors. This plugin never reads them.', 'wp-ai-agent' ) }</p>
			) }
			{ provider === 'custom' && (
				<TextControl label={ __( 'Base URL', 'wp-ai-agent' ) } value={ baseUrl } onChange={ setBaseUrl } help={ __( 'Example: http://host.docker.internal:11434/v1 for Ollama on the Windows host.', 'wp-ai-agent' ) } />
			) }
			<SelectControl label={ __( 'Model', 'wp-ai-agent' ) } value={ model } options={ modelOptions } onChange={ setModel } />
			<TextControl label={ __( 'Model id', 'wp-ai-agent' ) } value={ model } onChange={ setModel } help={ __( 'You can type a model that is not in the list.', 'wp-ai-agent' ) } />
			{ provider !== 'wordpress' && provider !== 'stub' && (
				<TextControl
					label={ __( 'API key', 'wp-ai-agent' ) }
					type="password"
					value={ apiKey }
					onChange={ setApiKey }
					help={ settings.has_key && provider === settings.provider ? __( 'A key is already stored. Leave this blank to keep it.', 'wp-ai-agent' ) : __( 'Stored encrypted with a key derived from the WordPress salts.', 'wp-ai-agent' ) }
				/>
			) }
			<SelectControl label={ __( 'Chat language', 'wp-ai-agent' ) } value={ language } options={ [
				{ label: __( 'Match the message', 'wp-ai-agent' ), value: 'auto' },
				{ label: 'English', value: 'en' },
				{ label: 'বাংলা', value: 'bn' },
			] } onChange={ setLanguage } />
			<TextareaControl label={ __( 'Extra health-check URLs', 'wp-ai-agent' ) } help={ __( 'One path or URL per line. Shop, cart, and checkout are added when WooCommerce is active.', 'wp-ai-agent' ) } value={ healthPaths } onChange={ setHealthPaths } />
			<TextControl label={ __( 'GitHub repository', 'wp-ai-agent' ) } value={ githubRepo } onChange={ setGithubRepo } help={ __( 'owner/name', 'wp-ai-agent' ) } />
			<TextControl label={ __( 'GitHub token', 'wp-ai-agent' ) } type="password" value={ githubToken } onChange={ setGithubToken } help={ settings.has_github_token ? __( 'A token is stored. Leave this blank to keep it.', 'wp-ai-agent' ) : '' } />
			<ToggleControl label={ __( 'AI Debug mode', 'wp-ai-agent' ) } checked={ debugMode } onChange={ setDebugMode } />
			<Button variant="primary" onClick={ save }>{ __( 'Save settings', 'wp-ai-agent' ) }</Button>
			{ usage && (
				<div>
					<h3>{ __( 'Token log', 'wp-ai-agent' ) }</h3>
					<p className="wpaa-note">
						{ __( 'Estimated spend', 'wp-ai-agent' ) }: ${ Number( usage.totals.estimated_cost ).toFixed( 4 ) }. { usage.note }
					</p>
					<table className="wpaa-table">
						<thead>
							<tr>
								<th>{ __( 'When', 'wp-ai-agent' ) }</th>
								<th>{ __( 'Model', 'wp-ai-agent' ) }</th>
								<th>{ __( 'Tokens', 'wp-ai-agent' ) }</th>
								<th>{ __( 'Estimate', 'wp-ai-agent' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ ( usage.items || [] ).map( ( row, index ) => (
								<tr key={ index }>
									<td>{ row.created_at }</td>
									<td>{ row.model }</td>
									<td>{ row.prompt_tokens + row.completion_tokens }</td>
									<td>${ Number( row.estimated_cost ).toFixed( 4 ) }</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) }
		</div>
	);
}

function Conflicts() {
	const [ rows, setRows ] = useState( [] );
	const [ note, setNote ] = useState( '' );
	useEffect( () => {
		api( '/conflicts' ).then( ( data ) => setRows( data.plugins || [] ) ).catch( ( e ) => setNote( e.message ) );
	}, [] );
	const probe = async ( plugin ) => {
		setNote( '' );
		try {
			const result = await api( '/conflicts/probe', { method: 'POST', data: { plugins: [ plugin ] } } );
			setNote( result.detail || '' );
		} catch ( e ) {
			setNote( e.message );
		}
	};
	return (
		<div className="wpaa-panel">
			<p className="wpaa-note">{ __( 'Errors are grouped by the plugin that owns the file. Probing skips a plugin for one front-page request and does not deactivate it.', 'wp-ai-agent' ) }</p>
			{ note && <p>{ note }</p> }
			{ rows.map( ( row ) => (
				<div className="wpaa-card" key={ row.plugin || 'unknown' }>
					<div>
						<strong>{ row.plugin || __( 'Unknown file', 'wp-ai-agent' ) }</strong>
						<div className="wpaa-note">{ row.count } · { row.sample }</div>
					</div>
					{ row.plugin && <Button variant="secondary" onClick={ () => probe( row.plugin ) }>{ __( 'Probe without this plugin', 'wp-ai-agent' ) }</Button> }
				</div>
			) ) }
			{ ! rows.length && <p>{ __( 'No plugin errors have been captured.', 'wp-ai-agent' ) }</p> }
		</div>
	);
}

function Scan() {
	const [ findings, setFindings ] = useState( [] );
	const [ note, setNote ] = useState( '' );
	useEffect( () => {
		api( '/scan' ).then( ( data ) => setFindings( data.findings || [] ) ).catch( ( e ) => setNote( e.message ) );
	}, [] );
	const fix = async () => {
		setNote( '' );
		try {
			const staged = await api( '/scan/fix-xmlrpc', { method: 'POST' } );
			setNote( ( staged.title || '' ) + ' ' + __( 'is staged. Approve it in Chat or Timeline.', 'wp-ai-agent' ) );
		} catch ( e ) {
			setNote( e.message );
		}
	};
	return (
		<div className="wpaa-panel">
			{ note && <p>{ note }</p> }
			{ findings.map( ( item ) => (
				<div className="wpaa-card" key={ item.id }>
					<div>
						<strong>{ item.title }</strong>
						<div className="wpaa-note">{ item.severity } · { item.detail }</div>
					</div>
					{ item.fix === 'xmlrpc' && <Button variant="secondary" onClick={ fix }>{ __( 'Stage XML-RPC fix', 'wp-ai-agent' ) }</Button> }
				</div>
			) ) }
		</div>
	);
}

function Shop() {
	const [ report, setReport ] = useState( null );
	const [ note, setNote ] = useState( '' );
	useEffect( () => {
		api( '/woo/report?period=month' ).then( setReport ).catch( ( e ) => setNote( e.message ) );
	}, [] );
	if ( note ) {
		return <div className="wpaa-panel"><p>{ note }</p></div>;
	}
	if ( ! report ) {
		return <Spinner />;
	}
	return (
		<div className="wpaa-panel">
			<p>{ __( 'Orders this month', 'wp-ai-agent' ) }: { report.orders }. { __( 'Revenue', 'wp-ai-agent' ) }: { report.revenue }</p>
			<ul>
				{ ( report.top || [] ).map( ( row ) => <li key={ row.name }>{ row.name } · { row.qty }</li> ) }
			</ul>
			<p className="wpaa-note">{ __( 'Ask in chat to change prices, create a coupon, or look up an order. Those writes wait for approval.', 'wp-ai-agent' ) }</p>
		</div>
	);
}

function Explain() {
	const [ target, setTarget ] = useState( 'woocommerce/woocommerce.php' );
	const [ result, setResult ] = useState( null );
	const [ note, setNote ] = useState( '' );
	const run = async () => {
		setNote( '' );
		try {
			setResult( await api( '/explain', { method: 'POST', data: { target } } ) );
		} catch ( e ) {
			setNote( e.message );
		}
	};
	return (
		<div className="wpaa-panel">
			<TextControl label={ __( 'Plugin file or path', 'wp-ai-agent' ) } value={ target } onChange={ setTarget } />
			<Button variant="primary" onClick={ run }>{ __( 'Explain', 'wp-ai-agent' ) }</Button>
			{ note && <p>{ note }</p> }
			{ result && (
				<div>
					<h3>{ result.name }</h3>
					<p>{ result.summary }</p>
					<p className="wpaa-note">{ __( 'Hooks', 'wp-ai-agent' ) }: { ( result.hooks || [] ).slice( 0, 12 ).join( ', ' ) }</p>
					<p className="wpaa-note">{ __( 'Routes', 'wp-ai-agent' ) }: { ( result.routes || [] ).slice( 0, 8 ).join( ', ' ) }</p>
				</div>
			) }
		</div>
	);
}

function GitHub() {
	const [ note, setNote ] = useState( '' );
	const push = async () => {
		setNote( '' );
		try {
			const result = await api( '/github/export', { method: 'POST' } );
			setNote( result.repo + ' ' + result.branch );
		} catch ( e ) {
			setNote( e.message );
		}
	};
	return (
		<div className="wpaa-panel">
			<p className="wpaa-note">{ __( 'Saves a GitHub token in Settings, then creates a branch with the companion plugin. Nothing on this site is changed.', 'wp-ai-agent' ) }</p>
			<Button variant="primary" onClick={ push }>{ __( 'Export companion plugin', 'wp-ai-agent' ) }</Button>
			{ note && <p>{ note }</p> }
		</div>
	);
}

function App() {
	const [ boot, setBoot ] = useState( null );
	const [ error, setError ] = useState( '' );

	const load = () => {
		api( '/bootstrap' ).then( setBoot ).catch( ( e ) => setError( e.message ) );
	};
	useEffect( load, [] );

	if ( error ) {
		return <Notice status="error">{ error }</Notice>;
	}
	if ( ! boot ) {
		return <Spinner />;
	}

	return (
		<div className="wpaa">
			<header className="wpaa-mast">
				<div>
					<p className="wpaa-kicker">Code Saucer</p>
					<h2>{ __( 'WP AI Agent', 'wp-ai-agent' ) }</h2>
					<p className="wpaa-tagline">{ boot.tagline }</p>
				</div>
				<p className="wpaa-promise">{ __( 'Every change is previewed, backed up, and checked. A fatal error rolls it back.', 'wp-ai-agent' ) }</p>
			</header>
			<TabPanel
				tabs={ [
					{ name: 'chat', title: __( 'Chat', 'wp-ai-agent' ) },
					{ name: 'timeline', title: __( 'Timeline', 'wp-ai-agent' ) },
					{ name: 'debug', title: __( 'Debug', 'wp-ai-agent' ) },
					{ name: 'conflicts', title: __( 'Conflicts', 'wp-ai-agent' ) },
					{ name: 'scan', title: __( 'Scan', 'wp-ai-agent' ) },
					{ name: 'shop', title: __( 'Shop', 'wp-ai-agent' ) },
					{ name: 'explain', title: __( 'Explain', 'wp-ai-agent' ) },
					{ name: 'github', title: __( 'GitHub', 'wp-ai-agent' ) },
					{ name: 'settings', title: __( 'Settings', 'wp-ai-agent' ) },
				] }
			>
				{ ( tab ) => (
					<div>
						{ tab.name === 'chat' && <Chat plugins={ boot.plugins } /> }
						{ tab.name === 'timeline' && <Timeline /> }
						{ tab.name === 'debug' && <Debug /> }
						{ tab.name === 'conflicts' && <Conflicts /> }
						{ tab.name === 'scan' && <Scan /> }
						{ tab.name === 'shop' && <Shop /> }
						{ tab.name === 'explain' && <Explain /> }
						{ tab.name === 'github' && <GitHub /> }
						{ tab.name === 'settings' && <Settings boot={ boot } onSaved={ load } /> }
					</div>
				) }
			</TabPanel>
		</div>
	);
}

const root = document.getElementById( 'wpaa-app' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
