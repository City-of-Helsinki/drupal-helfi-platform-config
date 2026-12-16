<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

/**
 * The kind of a place mention, as returned by the place-mentions service.
 */
enum MentionType: string {

  case Address = 'address';
  case Street = 'street';
  case DistrictName = 'district_name';
  case DistrictNumber = 'district_number';
  case Block = 'block';
  case PropertyId = 'property_id';
  case PlanNumber = 'plan_number';
  case NamedPlace = 'named_place';

}
