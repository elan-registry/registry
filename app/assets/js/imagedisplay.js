/* exported carousel, load_picture, placeholder_url */
/**
 * Image Display JavaScript
 *
 * Handles carousel and image display functionality for car images.
 * Uses globally configured thumbnail sizes from ELAN_CONFIG.
 */

// Default configuration (fallback if not set)
if (typeof ELAN_CONFIG === 'undefined') {
    window.ELAN_CONFIG = {
        THUMBNAIL_SIZE: 100,
        RESPONSIVE_SIZE: 300
    };
}

function carousel(row, carid = null) {
    var effectiveCarId = carid;
    if (effectiveCarId == null) {
        effectiveCarId = row['id'];
    }

    img_path = img_root + effectiveCarId + '/';

    // Images can be csv or JSON
    var images;
    try {
        images = JSON.parse(row['image']);
    } catch (_e) {
        images = row['image'].split(',');
    }

    // Names of files that no longer exist on disk. The history API sets this;
    // list rows do not, so they rely on the error listener below.
    const missing = Array.isArray(row['missing_images']) ? row['missing_images'] : [];

    var slideNumber;

    const id = Math.floor(Math.random() * 100); // Generate and ID number for the carousel in case there are more than 1 per page

    if (images.length === 1) {
        // 1 Image
        return load_picture(images[0], true, true, missing.indexOf(images[0]) !== -1);
    }

    var response = '<div id="slider"> <div id="myCarousel-' + id + '" class="carousel slide shadow"> <div class="carousel-inner"> <div class="carousel-inner"> ';
    var active = 'carousel-item active';
    for (slideNumber = 0; slideNumber < images.length; slideNumber++) {
        response += "<div class='" + active + "' data-slide-number='" + slideNumber + "'>";
        response += load_picture(images[slideNumber], false, slideNumber === 0, missing.indexOf(images[slideNumber]) !== -1);
        response += '</div>';
        active = 'carousel-item';
    }
    response += '</div><a class="carousel-control-prev" href="#myCarousel-' + id + '" role="button" data-bs-slide="prev">';
    response += '<span class="carousel-control-prev-icon" aria-hidden="true" > </span>';
    response += '<span class="visually-hidden">Previous</span></a> <a class="carousel-control-next" href="#myCarousel-' + id + '" role="button" data-bs-slide="next">';
    response += '<span class="carousel-control-next-icon" aria-hidden="true" ></span> <span class="visually-hidden">Next</span> </a>';
    response += '</div>';

    return response;
}

function placeholder_url() {
    // The page sets img_root and it must end in "userimages/" (ELAN_IMAGE_DIR).
    // Strip that suffix to get the site root; the placeholder lives in app/assets/img/.
    return img_root.replace(/userimages\/$/, '') + 'app/assets/img/elan-placeholder.svg';
}

function load_picture(image, thumbnail = null, isPrimary = false, missing = false) {
    var html;

    const index = image.lastIndexOf('.');
    const filename = image.substr(0, index);
    const extension = image.substr((index + 1));

    const thumbnailSize = ELAN_CONFIG.THUMBNAIL_SIZE;
    const responsiveSize = ELAN_CONFIG.RESPONSIVE_SIZE;

    if (missing) {
        // No srcset: the browser would request the candidate files that are gone.
        const missingLoading = isPrimary ? '' : 'loading="lazy" ';
        const missingClass = thumbnail ? 'img-fluid' : 'card-img-top';
        return '<img data-car-photo ' + missingLoading + 'class="' + missingClass + '" src="' + placeholder_url() + '"' +
            ' width="' + thumbnailSize + '" height="' + thumbnailSize + '"' +
            ' style="object-fit: contain" alt="Photo no longer available" title="Photo no longer available"> ';
    }

    if (thumbnail) {
        html = '<img data-car-photo src="' + img_path + filename + '-resized-' + thumbnailSize + '.' + extension + '" width="' + thumbnailSize + '" height="' + thumbnailSize + '" alt="elan" loading="lazy" class="img-fluid"> ';
    } else {
        // Only lazy load images that are not the primary (first) image in a carousel
        const loadingAttr = isPrimary ? '' : 'loading="lazy" ';
        html = '<img data-car-photo ' + loadingAttr + 'class="card-img-top" src="' + img_path + filename + '-resized-' + thumbnailSize + '.' + extension + '"';
        html += ' sizes="5vw" ';
        html += ' width="' + thumbnailSize + '" ';
        html += ' height="' + thumbnailSize + '" ';
        html += 'srcset="';
        html += img_path + filename + '-resized-' + thumbnailSize + '.' + extension + ' ' + thumbnailSize + 'w,';
        html += img_path + filename + '-resized-' + responsiveSize + '.' + extension + ' ' + responsiveSize + 'w"';
        html += 'alt="Elan" > ';
    }
    return html;
}

// Fallback for photos the server did not flag in missing_images: car-list rows
// (which never get that field) and files removed after the page loaded. The
// error event does not bubble, so one capture-phase listener on document
// covers every rendered photo. data-fallback stops a loop if the placeholder
// fails too.
document.addEventListener('error', function (event) {
    const img = event.target;
    if (!img || img.tagName !== 'IMG' || !img.hasAttribute('data-car-photo') || img.hasAttribute('data-fallback')) {
        return;
    }
    img.setAttribute('data-fallback', '1');
    img.removeAttribute('srcset');
    img.removeAttribute('sizes');
    img.setAttribute('src', placeholder_url());
    img.setAttribute('alt', 'Photo no longer available');
    img.setAttribute('title', 'Photo no longer available');
    img.style.objectFit = 'contain';
}, true);
