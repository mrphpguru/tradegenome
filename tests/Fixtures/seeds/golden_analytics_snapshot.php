<?php

return array (
  'carol' => 
  array (
    'execution_behavior' => 
    array (
      'sample_size' => 8,
      'rows' => 
      array (
        'trade_count' => 
        array (
          'value' => '8',
          'unit' => 'count',
          'sample_size' => 8,
        ),
        'scale_in_frequency' => 
        array (
          'value' => '0.50',
          'unit' => 'count',
          'sample_size' => 8,
        ),
        'partial_exit_frequency' => 
        array (
          'value' => '0.00',
          'unit' => 'count',
          'sample_size' => 8,
        ),
        'stop_hit_frequency' => 
        array (
          'value' => '0.00',
          'unit' => 'count',
          'sample_size' => 8,
        ),
        'target_hit_frequency' => 
        array (
          'value' => '0.00',
          'unit' => 'count',
          'sample_size' => 8,
        ),
        'hedge_usage_frequency' => 
        array (
          'value' => '0.0000',
          'unit' => 'pct',
          'sample_size' => 8,
        ),
        'average_hold_minutes' => 
        array (
          'value' => '105.0',
          'unit' => 'minutes',
          'sample_size' => 8,
        ),
      ),
    ),
    'signal_correlation' => 
    array (
      'sample_size' => 8,
      'min_sample_size' => 3,
      'rows' => 
      array (
        'oversized_position' => 
        array (
          'matching_sample_size' => 4,
          'complement_sample_size' => 4,
          'sufficient' => true,
        ),
        'averaged_loser' => 
        array (
          'matching_sample_size' => 4,
          'complement_sample_size' => 4,
          'sufficient' => true,
        ),
      ),
    ),
    'workflow_friction' => 
    array (
      'total_events' => 20,
      'row_count' => 4,
    ),
  ),
  'alice' => 
  array (
    'execution_behavior' => 
    array (
      'sample_size' => 4,
      'rows' => 
      array (
        'trade_count' => 
        array (
          'value' => '4',
          'unit' => 'count',
          'sample_size' => 4,
        ),
        'scale_in_frequency' => 
        array (
          'value' => '1.00',
          'unit' => 'count',
          'sample_size' => 4,
        ),
        'partial_exit_frequency' => 
        array (
          'value' => '0.00',
          'unit' => 'count',
          'sample_size' => 4,
        ),
        'stop_hit_frequency' => 
        array (
          'value' => '0.00',
          'unit' => 'count',
          'sample_size' => 4,
        ),
        'target_hit_frequency' => 
        array (
          'value' => '0.00',
          'unit' => 'count',
          'sample_size' => 4,
        ),
        'hedge_usage_frequency' => 
        array (
          'value' => '0.0000',
          'unit' => 'pct',
          'sample_size' => 4,
        ),
        'average_hold_minutes' => 
        array (
          'value' => '180.0',
          'unit' => 'minutes',
          'sample_size' => 4,
        ),
      ),
    ),
    'signal_correlation' => 
    array (
      'sample_size' => 4,
      'min_sample_size' => 3,
      'rows' => 
      array (
        'scaled_winner' => 
        array (
          'matching_sample_size' => 4,
          'complement_sample_size' => 0,
          'sufficient' => false,
        ),
      ),
    ),
    'workflow_friction' => 
    array (
      'total_events' => 8,
      'row_count' => 4,
    ),
  ),
  'eve' => 
  array (
    'execution_behavior' => 
    array (
      'sample_size' => 14,
      'rows' => 
      array (
        'trade_count' => 
        array (
          'value' => '14',
          'unit' => 'count',
          'sample_size' => 14,
        ),
        'scale_in_frequency' => 
        array (
          'value' => '0.00',
          'unit' => 'count',
          'sample_size' => 14,
        ),
        'partial_exit_frequency' => 
        array (
          'value' => '0.00',
          'unit' => 'count',
          'sample_size' => 14,
        ),
        'stop_hit_frequency' => 
        array (
          'value' => '0.00',
          'unit' => 'count',
          'sample_size' => 14,
        ),
        'target_hit_frequency' => 
        array (
          'value' => '0.00',
          'unit' => 'count',
          'sample_size' => 14,
        ),
        'hedge_usage_frequency' => 
        array (
          'value' => '0.0000',
          'unit' => 'pct',
          'sample_size' => 14,
        ),
        'average_hold_minutes' => 
        array (
          'value' => '120.0',
          'unit' => 'minutes',
          'sample_size' => 14,
        ),
      ),
    ),
    'signal_correlation' => 
    array (
      'sample_size' => 14,
      'min_sample_size' => 3,
      'rows' => 
      array (
      ),
    ),
    'workflow_friction' => 
    array (
      'total_events' => 28,
      'row_count' => 4,
    ),
    'strategy_evolution' => 
    array (
      'sample_size' => 14,
      'row_count' => 3,
      'rows' => 
      array (
        0 => 
        array (
          'label' => 'v1',
          'sample_size' => 5,
        ),
        1 => 
        array (
          'label' => 'v2',
          'sample_size' => 4,
        ),
        2 => 
        array (
          'label' => 'v3',
          'sample_size' => 5,
        ),
      ),
    ),
  ),
);
