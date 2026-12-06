'use strict';

// D-514 (owner 6 Dec 2026, "approve and build it"): the images that sign for
// the company are protected.
//  - A protected founder account's (MD / ED) signature and designation seal
//    can be uploaded or removed only by a founder — the MD or the ED, for
//    either founder (D-516, owner 6 Dec 2026: the founders may change each
//    other's; was "only that person", D-514).
//  - The company seal and the fallback signature (Settings › Documents ›
//    Assets) can be replaced or deleted only by a protected founder account.
// Admin and System Administrator keep everything else (logo, watermark,
// other people's signatures). Same rule in PHP: Services/FounderAssetGuard.php.

const userRepository = require('../repositories/userRepository');

const OWN_ONLY_MESSAGE = 'This is a protected founder account — only the Managing Director or the Executive Director can change its signature or seal.';
const COMPANY_MESSAGE = 'Only the Managing Director or the Executive Director can change the company seal or the fallback signature.';
const FOUNDER_ONLY_TYPES = ['seal', 'signature'];

function isFounder(user) {
  return !!user && parseInt(user.is_protected_account, 10) === 1;
}

async function canChangeUserImages(actor, targetUserId) {
  const target = await userRepository.findById(targetUserId);
  if (!target || !isFounder(target)) return true;
  return isFounder(actor); // D-516
}

function canChangeCompanyAsset(actor, assetType) {
  if (!FOUNDER_ONLY_TYPES.includes(assetType)) return true;
  return isFounder(actor);
}

module.exports = { OWN_ONLY_MESSAGE, COMPANY_MESSAGE, FOUNDER_ONLY_TYPES, isFounder, canChangeUserImages, canChangeCompanyAsset };
