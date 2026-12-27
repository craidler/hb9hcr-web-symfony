import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['file', 'dummy'];

    update() {
        this.dummyTarget.value = this.fileTarget.files.length > 0
            ? this.fileTarget.files[0].name
            : '';
    }
}
