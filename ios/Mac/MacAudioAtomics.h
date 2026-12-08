// 4.42.0: the Mac app's one bridging header (target CaseManagementMac only; project.yml).
//
// Acquire and release loads and stores for the counters of the ring buffer between Core Audio's
// real-time thread and the recording's writer queue (Mac/MacCallCapture.swift, MacSampleRing).
// C11 atomics: lock-free, and they never allocate or wait, so they are safe on the real-time
// thread. Swift's own atomics (the Synchronization module) need macOS 15; the app runs on 14.2.

#ifndef MacAudioAtomics_h
#define MacAudioAtomics_h

#include <stdatomic.h>
#include <stdint.h>

static inline int64_t cms_atomic_load(int64_t *value) {
    return atomic_load_explicit((_Atomic(int64_t) *)value, memory_order_acquire);
}

static inline void cms_atomic_store(int64_t *value, int64_t newValue) {
    atomic_store_explicit((_Atomic(int64_t) *)value, newValue, memory_order_release);
}

#endif /* MacAudioAtomics_h */
