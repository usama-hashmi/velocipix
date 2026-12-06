( function () {

    'use strict';

    const config = window.velocipixFrontend;

    if ( ! config || ! config.ajaxUrl || ! config.nonce || ! config.post_id ) {
        return;
    }

    const BATCH_SIZE = 20;
    const MAX_CONCURRENT_REQUESTS = 2;
    const LATE_COLLECTION_WINDOW = 400;
    // Hard cap to protect the browser and AJAX endpoint on unusually large pages.
    const MAX_CANDIDATES = 500;
    const candidates = new Map();
    const scannedBackgrounds = new Set();
    const queue = [];
    const queuedCandidateKeys = new Set();
    const pendingLazyImages = new Set();
    const diagnostics = {
        backgroundCandidates: 0,
        batchesCreated: 0,
        duplicatesRemoved: 0,
        externalSkipped: 0,
        failedRequests: 0,
        maxConcurrency: MAX_CONCURRENT_REQUESTS,
        normalCandidates: 0,
        truncatedCandidates: 0,
        unsupportedSkipped: 0,
    };
    let activeRequests = 0;
    let finalized = false;
    let lateDispatchTimer = null;

    function debug( message, data ) {

        if ( config.debug ) {
            console.log( '[VelociPix Frontend Analysis] ' + message, data || {} );
        }
    }

    function getAttachmentId( element ) {

        const className = element.getAttribute( 'class' ) || '';
        const match = className.match( /(?:^|\s)wp-image-(\d+)(?:\s|$)/ );

        return match ? parseInt( match[ 1 ], 10 ) : 0;
    }

    function normalizeUrl( url ) {

        try {
            return new URL( url, window.location.href ).href;
        } catch ( error ) {
            return '';
        }
    }

    function isSupportedLocalImage( url, attachmentId ) {

        const normalizedUrl = normalizeUrl( url );

        if ( ! normalizedUrl ) {
            diagnostics.unsupportedSkipped++;
            return false;
        }

        const parsedUrl = new URL( normalizedUrl );

        if ( ! /^https?:$/.test( parsedUrl.protocol ) ) {
            diagnostics.unsupportedSkipped++;
            return false;
        }

        if ( /\.svg$/i.test( parsedUrl.pathname ) ||
            ! /\.(jpe?g|png|gif|webp|avif)$/i.test( parsedUrl.pathname ) ) {
            diagnostics.unsupportedSkipped++;
            return false;
        }

        const isLocalUpload = ( config.uploadsBaseUrls || [] ).some(
            function ( baseUrl ) {
                return normalizedUrl.indexOf(
                    baseUrl.replace( /\/$/, '' ) + '/'
                ) === 0;
            }
        );

        const isAttachmentHost = ( config.attachmentHosts || [] ).some(
            function ( host ) {
                return parsedUrl.host === host;
            }
        );

        if ( ! isLocalUpload && ! isAttachmentHost ) {
            diagnostics.externalSkipped++;
            return false;
        }

        return normalizedUrl;
    }

    function addCandidate( candidate, type ) {

        const key = candidate.attachment_id
            ? config.post_id + ':attachment:' + candidate.attachment_id
            : config.post_id + ':url:' + candidate.image_url;
        const existing = candidates.get( key );

        if ( existing ) {
            diagnostics.duplicatesRemoved++;

            if ( candidate.ratio > existing.ratio ) {
                candidates.set( key, candidate );
            }

            return;
        }

        if ( candidates.size >= MAX_CANDIDATES ) {
            diagnostics.truncatedCandidates++;
            return;
        }

        candidates.set( key, candidate );

        if ( finalized ) {
            queueLateCandidate( key );
        }

        if ( 'background' === type ) {
            diagnostics.backgroundCandidates++;
        } else {
            diagnostics.normalCandidates++;
        }
    }

    function collectImage( image ) {

        const renderedWidth = image.clientWidth;
        const naturalWidth = image.naturalWidth;
        const attachmentId = getAttachmentId( image );
        const imageUrl = isSupportedLocalImage(
            image.currentSrc || image.src,
            attachmentId
        );

        if ( ! imageUrl ) {
            return;
        }

        if ( ! renderedWidth || ! naturalWidth ) {
            watchLazyImage( image );
            return;
        }

        addCandidate(
            {
                attachment_id: attachmentId,
                image_url: imageUrl,
                rendered_width: renderedWidth,
                natural_width: naturalWidth,
                ratio: Number( ( naturalWidth / renderedWidth ).toFixed( 2 ) ),
                page_url: window.location.href,
            },
            'image'
        );
    }

    function watchLazyImage( image ) {

        if (
            pendingLazyImages.has( image )
            || pendingLazyImages.size >= MAX_CANDIDATES
        ) {
            return;
        }

        pendingLazyImages.add( image );

        image.addEventListener( 'load', function () {
            pendingLazyImages.delete( image );
            collectImage( image );
        }, { once: true } );
    }

    function getBackgroundUrls( backgroundImage ) {

        const urls = [];
        const pattern = /url\(\s*(?:"([^"]*)"|'([^']*)'|([^\s)]+))\s*\)/gi;
        let match;

        while ( ( match = pattern.exec( backgroundImage ) ) !== null ) {
            const url = ( match[ 1 ] || match[ 2 ] || match[ 3 ] || '' ).trim();

            if ( url && ! /^[a-z-]+\(/i.test( url ) ) {
                urls.push( url );
            }
        }

        return urls;
    }

    function collectBackground( element, attachmentId ) {

        [ '', '::before', '::after' ].forEach( function ( pseudoElement ) {
            const backgroundImage = getComputedStyle(
                element,
                pseudoElement || null
            ).backgroundImage;

            if ( ! backgroundImage || 'none' === backgroundImage ) {
                return;
            }

            getBackgroundUrls( backgroundImage ).forEach( function ( url ) {
                const imageUrl = isSupportedLocalImage( url, attachmentId );
                const discoveryKey = [
                    attachmentId || 0,
                    imageUrl,
                    pseudoElement,
                    element.dataset.id || '',
                ].join( ':' );

                if ( ! imageUrl || scannedBackgrounds.has( discoveryKey ) ) {
                    if ( imageUrl ) {
                        diagnostics.duplicatesRemoved++;
                    }
                    return;
                }

                scannedBackgrounds.add( discoveryKey );

                const image = new Image();
                let analyzed = false;

                const analyze = function () {
                    if ( analyzed ) {
                        return;
                    }

                    analyzed = true;

                    if ( ! element.clientWidth || ! image.naturalWidth ) {
                        return;
                    }

                    addCandidate(
                        {
                            attachment_id: attachmentId || 0,
                            image_url: imageUrl,
                            rendered_width: element.clientWidth,
                            natural_width: image.naturalWidth,
                            ratio: Number(
                                ( image.naturalWidth / element.clientWidth ).toFixed( 2 )
                            ),
                            page_url: window.location.href,
                        },
                        'background'
                    );
                };

                image.onload = analyze;
                image.onerror = function () {
                    analyzed = true;
                };
                image.src = imageUrl;

                if ( image.complete ) {
                    analyze();
                }
            } );
        } );
    }

    function enqueueCandidates() {

        if ( finalized ) {
            return;
        }

        finalized = true;

        candidates.forEach( function ( candidate, key ) {
            queueCandidate( key );
        } );

        if ( config.debug ) {
            debug( 'Discovery complete', {
                candidates: candidates.size,
                plannedBatches: Math.ceil(
                    queue.length / BATCH_SIZE
                ),
                diagnostics: diagnostics,
            } );
        }

        sendNextBatches( true );
    }

    function queueCandidate( key ) {

        if ( queuedCandidateKeys.has( key ) ) {
            return;
        }

        queuedCandidateKeys.add( key );
        queue.push( key );
    }

    function queueLateCandidate( key ) {

        queueCandidate( key );

        if ( queue.length >= BATCH_SIZE ) {
            clearLateDispatchTimer();
            sendNextBatches( false );

            if ( queue.length % BATCH_SIZE ) {
                scheduleLateDispatch();
            }

            return;
        }

        scheduleLateDispatch();
    }

    function scheduleLateDispatch() {

        clearLateDispatchTimer();

        lateDispatchTimer = window.setTimeout( function () {
            lateDispatchTimer = null;
            sendNextBatches( true );
        }, LATE_COLLECTION_WINDOW );
    }

    function clearLateDispatchTimer() {

        if ( null !== lateDispatchTimer ) {
            window.clearTimeout( lateDispatchTimer );
            lateDispatchTimer = null;
        }
    }

    function sendNextBatches( allowPartialBatch ) {

        while (
            activeRequests < MAX_CONCURRENT_REQUESTS
            && queue.length
            && ( allowPartialBatch || queue.length >= BATCH_SIZE )
        ) {
            const keys = queue.splice( 0, BATCH_SIZE );
            const items = keys.map( function ( key ) {
                return candidates.get( key );
            } ).filter( Boolean );

            if ( ! items.length ) {
                continue;
            }
            activeRequests++;
            diagnostics.batchesCreated++;

            debug( 'Sending batch', {
                currentConcurrency: activeRequests,
                size: items.length,
            } );

            fetch(
                config.ajaxUrl,
                {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                    },
                    body: new URLSearchParams(
                        {
                            action: 'velocipix_frontend_analysis',
                            nonce: config.nonce,
                            post_id: config.post_id,
                            items: JSON.stringify( items ),
                        }
                    ),
                }
            )
                .then( function ( response ) {
                    if ( ! response.ok ) {
                        throw new Error( 'Request failed' );
                    }

                    return response.json();
                } )
                .then( function ( response ) {
                    debug( 'Batch complete', {
                        size: items.length,
                        response: response.data || {},
                    } );
                } )
                .catch( function () {
                    diagnostics.failedRequests++;
                } )
                .then( function () {
                    activeRequests--;
                    sendNextBatches( null === lateDispatchTimer );
                } );
        }
    }

    window.addEventListener( 'load', function () {
        Array.from( document.querySelectorAll( 'img' ) ).forEach( collectImage );

        Array.from(
            document.querySelectorAll( '.elementor-element, .elementor-element *' )
        ).forEach( function ( element ) {
            const elementId = element.dataset.id || '';
            const attachmentId = parseInt(
                ( config.backgroundAttachments || {} )[ elementId ] || 0,
                10
            );

            collectBackground( element, attachmentId );
        } );

        window.setTimeout( enqueueCandidates, 2000 );
    } );
}() );
